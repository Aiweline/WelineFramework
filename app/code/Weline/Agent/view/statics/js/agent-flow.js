/**
 * 可视化角色流程编辑/运行页（Weline_Agent）— Coze 式节点画布
 *
 * 节点收起 = 小卡片（序号 + 角色 + 状态），点击展开 = 行内配置卡
 * （角色 / 标签 / 提示词覆盖 / 排序 / 删除）。节点可拖拽布局，
 * x/y 随流程持久化；顺序语义仍由 nodes 数组决定（执行链），
 * 「自动排列」一键重置为水平链式布局。
 * v1 串行拓扑：保存时按节点顺序自动生成链式 edges。
 * 运行走 agent.flow_run 可恢复任务，SSE 事件驱动节点状态。
 */
(function () {
    'use strict';

    const API = '/agent/api/v1/flow';
    const NODE_W = 216;          // 收起卡片宽
    const NODE_GAP_X = 90;       // 自动布局水平间距
    const NODE_GAP_Y = 60;       // 自动布局垂直间距
    const WORLD_PAD = 48;

    function apiGet(path) {
        return fetch(path + (path.indexOf('?') >= 0 ? '&' : '?') + '_=' + Date.now(), {
            headers: { 'Accept': 'application/json' }, credentials: 'same-origin',
        }).then(function (r) { return r.json(); });
    }
    /* boot 腿级重试（2026-12-08 空列表修复）：WLS 准入内存压力拒绝是间歇 503 HTML——
       单次 r.json() 抛错会拖垮 Promise.all 整页空壳。逐腿短退避重试 3 次；
       全败后由调用方按腿降级（仅 flows 腿失败才整页提示），SSE/轮询异步通道不受影响。 */
    function apiGetRetry(path, attempts) {
        attempts = attempts || 3;
        var delay = 600;
        var attempt = function (n) {
            return apiGet(path).catch(function (e) {
                if (n >= attempts) throw e;
                return new Promise(function (res) { setTimeout(res, delay * n); }).then(function () { return attempt(n + 1); });
            });
        };
        return attempt(1);
    }
    function apiPost(path, body, opts) {
        // REQ-034 验收修复：一次性动作（派单/优化）上游 LLM 调用可能数十秒甚至挂死，
        // 无超时会让 busy 永真、抽屉永久卡死——超时兜底保证状态必复位
        var timeoutMs = (opts && opts.timeoutMs) || 60000;
        var ctl = new AbortController();
        var timer = setTimeout(function () { ctl.abort(); }, timeoutMs);
        return fetch(path, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(body || {}), credentials: 'same-origin',
            signal: ctl.signal,
        }).then(function (r) { return r.json(); })
          .finally(function () { clearTimeout(timer); });
    }
    /* 产物文件类型 → {icon, label, class}；右侧列表一眼定位视频/图片/PDF/文档等 */
    function deliverableKindBadge(d) {
        d = d || {};
        var path = String(d.path || '');
        var name = String(d.name || '');
        var url = String(d.url || '');
        var ext = (/\.([a-zA-Z0-9]{1,8})(?:[?#].*)?$/.exec(path) || /\.([a-zA-Z0-9]{1,8})(?:[?#].*)?$/.exec(name) || /\.([a-zA-Z0-9]{1,8})(?:[?#].*)?$/.exec(url) || [])[1] || '';
        ext = ext.toLowerCase();
        var type = String(d.type || '').toLowerCase();
        var map = {
            mp4: ['🎬', '视频'], m4v: ['🎬', '视频'], webm: ['🎬', '视频'], mov: ['🎬', '视频'], mkv: ['🎬', '视频'],
            mp3: ['🎵', '音频'], wav: ['🎵', '音频'], flac: ['🎵', '音频'], m4a: ['🎵', '音频'], aac: ['🎵', '音频'], ogg: ['🎵', '音频'],
            png: ['🖼️', '图片'], jpg: ['🖼️', '图片'], jpeg: ['🖼️', '图片'], webp: ['🖼️', '图片'], gif: ['🖼️', '图片'], svg: ['🖼️', '图片'], avif: ['🖼️', '图片'],
            pdf: ['📕', 'PDF'],
            md: ['📝', '文档'], markdown: ['📝', '文档'], txt: ['📄', '文本'], log: ['📄', '日志'],
            json: ['🧾', 'JSON'], csv: ['📊', '表格'], xlsx: ['📊', '表格'], xls: ['📊', '表格'],
            html: ['🌐', '网页'], htm: ['🌐', '网页'],
            zip: ['🗜️', '压缩包'], tar: ['🗜️', '压缩包'], gz: ['🗜️', '压缩包'],
        };
        var hit = map[ext];
        if (!hit) {
            if (/^(js|mjs|ts|tsx|jsx|vue|py|php|java|go|rs|c|cpp|sh|sql|rb|swift|kt|lua|yaml|yml|css|scss|xml|toml|ini)$/.test(ext)) {
                hit = ['⌨️', '代码'];
            }
        }
        // 无实体扩展名：按 type 兜底（artifact 常为视频/文件，document 为文档）
        if (!hit) {
            if (type === 'artifact') hit = ['📦', '产出'];
            else if (type === 'report') hit = ['📑', '报告'];
            else if (type === 'document') hit = ['📝', '文档'];
            else if (type === 'code') hit = ['⌨️', '代码'];
        }
        if (!hit) hit = ['📄', ext ? ext.toUpperCase().slice(0, 4) : '文件'];
        return { icon: hit[0], label: hit[1], ext: ext };
    }
    function el(tag, cls, text) {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text != null) n.textContent = text;
        return n;
    }
    function esc(s) {
        return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    // 统一轻提示（BUG-03）：替代原生 alert——非阻塞、正文可复制、自动消隐。
    // agent-toast.js 先于本 bundle 加载；极端缺失时退回 alert 不丢信息。
    function notify(msg, type) {
        if (window.agentToast) {
            // BUG-32：未显式传 type 时按文本前缀判型——✓/✅ 开头是成功反馈，
            // 默认 error 会让成功消息带上 ⚠ 红色样式（语义错位）
            if (!type) { var _m = String(msg || ''); type = (!/已(?:有|暂停|禁用|过期|超时|取消|达|满|截止)/.test(_m) && (/^\s*[\u2713\u2705]/.test(_m) || /已(?:经)?(?:保存|启动|生成|复制|完成|创建|更新|删除|撤销|重做|导出|导入|安装|应用|提交|发布|启用|恢复|绑定|切换|添加|重试|清理|同步|下载|推送|拉取|合并|扫描|连接|授权)/.test(_m))) ? 'success' : 'error'; }
            window.agentToast.show(msg, type);
        } else {
            window['alert'](msg);
        }
    }
    /* BUG-281：手动动作链 catch 盾统一文案——网络错误/60s 超时 abort/非 JSON 响应
       全部表现为 promise reject，无 catch 时用户点击后零反馈（unhandled rejection）。 */
    function notifyNetFail(what) {
        return function () { notify(what + '请求失败（网络错误或超时）——操作未完成，请重试'); };
    }
    function fmtTimeAgo(ts) {
        ts = parseInt(ts, 10) || 0;
        if (ts <= 0) return '—';
        var s = Math.max(0, Math.floor(Date.now() / 1000) - ts);
        if (s < 60) return '刚刚';
        if (s < 3600) return Math.floor(s / 60) + ' 分钟前';
        if (s < 86400) return Math.floor(s / 3600) + ' 小时前';
        return Math.floor(s / 86400) + ' 天前';
    }
    function fmtTokens(n) {
        n = parseInt(n, 10) || 0;
        if (n >= 1000000) return (n / 1000000).toFixed(1) + 'M';
        if (n >= 1000) return (n / 1000).toFixed(1) + 'k';
        return String(n);
    }
    function fmtRunDur(r) {
        var a = parseInt(r.started_time || r.created_time || 0, 10);
        var b = parseInt(r.finished_time || 0, 10);
        if (!a || !b || b < a) return '';
        var s = b - a;
        if (s < 60) return s + 's';
        return Math.floor(s / 60) + 'm' + (s % 60) + 's';
    }
    // BUG-84：run/node 状态 token 统一中文映射——此前仅 cancelled 有翻译，
    // done/failed/running 等裸英文直渲（「○ 上次：failed」混合语言满屏）。
    // 未知 token 原样兜底（不吞信息）。
    var RUN_STATUS_LABELS = {
        queued: '排队中', running: '运行中', awaiting_approval: '待审批',
        done: '已完成', completed: '已完成', success: '已完成',
        failed: '失败', error: '失败',
        cancelled: '已取消', expired: '已过期',
        recovery_unsafe: '恢复不安全', skipped: '已跳过', pending: '待执行'
    };
    function fmtRunStatus(st) {
        st = String(st || '');
        return RUN_STATUS_LABELS[st] || st;
    }
    // 工具事件单行简报：name(k=v) → result…（对齐聊天页工具块的信息密度）
    function toolBrief(p, withResult) {
        const name = (p && (p.skill_code || p.tool_name)) || 'tool';
        let args = '';
        const raw = p && p.arguments;
        if (raw) {
            let obj = raw;
            if (typeof raw === 'string') { try { obj = JSON.parse(raw); } catch (e) { obj = null; } }
            if (obj && typeof obj === 'object' && !Array.isArray(obj)) {
                args = Object.keys(obj).slice(0, 3).map(function (k) {
                    let v = obj[k];
                    if (typeof v === 'object' && v !== null) { try { v = JSON.stringify(v); } catch (e) { v = String(v); } }
                    v = String(v).replace(/\s+/g, ' ');
                    return k + '=' + (v.length > 40 ? v.slice(0, 40) + '…' : v);
                }).join(', ');
            } else {
                args = String(typeof raw === 'string' ? raw : JSON.stringify(raw)).replace(/\s+/g, ' ').slice(0, 60);
            }
        }
        let out = name + (args ? '(' + args + ')' : '');
        if (withResult) {
            let r = '';
            if (p && p.success === false) r = String(p.error || 'error');
            else {
                const res = p && p.result;
                r = typeof res === 'string' ? res : (res == null ? '' : JSON.stringify(res));
            }
            r = String(r || '').replace(/\s+/g, ' ').trim();
            if (r) out += ' → ' + (r.length > 80 ? r.slice(0, 80) + '…' : r);
        }
        return out;
    }
    // 过程事件单行文案（REQ-108：底部日志与右侧运行过程面板共用）
    function runProcText(kind, p) {
        switch (kind) {
            case 'agent_info': {
                var who = [p.role_name, p.agent_code].filter(Boolean).join(' \u00b7 ');
                var model = p.model_code ? ' \u00b7 ' + p.model_code : '';
                return '\u25c6 ' + (who || 'agent') + model;
            }
            case 'tool_call': return '\u2699 ' + toolBrief(p, false);
            case 'tool_result': return (p.success === false ? '\u2717 ' : '\u2713 ') + toolBrief(p, true);
            case 'tool_request': {
                var calls = Array.isArray(p.tool_calls) ? p.tool_calls : [];
                var names = calls.map(function (c) {
                    return c && (c.name || (c.function && c.function.name) || c.skill_code) || '';
                }).filter(Boolean);
                return names.length ? '\u2699 \u8bf7\u6c42\u5de5\u5177\uff1a' + names.join(', ') : '';
            }
            case 'iteration': return '\ud83d\udd01 \u8fed\u4ee3 ' + (p.iteration || '?') + '/' + (p.max || '?');
            case 'agent_status': return '\u00b7 ' + (p.message || p.status || '');
            case 'team_dispatch': return '\u21e2 ' + (p.line || 'team dispatch');
            case 'mention_reply': return '\ud83d\udcac ' + String(p.text || '').slice(0, 160);
            case 'goal_round': return '\ud83c\udfaf \u8f6e\u6b21 ' + (p.round || '?') + '/' + (p.max || '?');
            case 'approval_request': return '\u23f8 \u7b49\u5f85\u5ba1\u6279\uff1a' + (p.skill_code || p.tool_name || 'tool');
            case 'approval_result': return '\u2713 \u5ba1\u6279\uff1a' + (p.decision || 'done');
            case 'llm_retry': return '\u21bb \u6a21\u578b\u91cd\u8bd5 #' + (p.attempt || '?') + '\uff08' + (p.category || '') + '\u00b7' + (p.model || '') + '\uff09' + String(p.error || '').slice(0, 60);
        }
        return '';
    }
    function svgEl(tag, attrs) {
        const n = document.createElementNS('http://www.w3.org/2000/svg', tag);
        if (attrs) Object.keys(attrs).forEach(function (k) { n.setAttribute(k, attrs[k]); });
        return n;
    }

    /* 通用确认弹层：替代原生 confirm——统一视觉与团队页 tm-modal 一致，支持遮罩/ESC 关闭 */
    function afConfirm(message, onOk, title) {
        var old = document.getElementById('afConfirmModal');
        if (old) old.remove();
        var mask = el('div', 'af-modal-mask');
        mask.id = 'afConfirmModal';
        var box = el('div', 'af-modal');
        box.style.maxWidth = '400px';
        var head = el('div', 'af-modal-head');
        head.appendChild(el('span', 'af-modal-title', title || '确认操作'));
        var x = el('button', 'af-modal-x', '×');
        x.type = 'button';
        head.appendChild(x);
        box.appendChild(head);
        var body = el('div', 'af-modal-body');
        body.style.fontSize = '13px';
        body.style.color = 'var(--af-text, #eee)';
        body.style.whiteSpace = 'pre-wrap';
        body.textContent = message;
        box.appendChild(body);
        var foot = el('div', 'af-modal-foot');
        var cancel = el('button', null, '取消');
        cancel.type = 'button';
        var ok = el('button', 'af-btn-danger', '确定');
        ok.type = 'button';
        foot.appendChild(cancel);
        foot.appendChild(ok);
        box.appendChild(foot);
        mask.appendChild(box);
        document.body.appendChild(mask);
        var close = function () { mask.remove(); document.removeEventListener('keydown', onKey); };
        var onKey = function (e) { if (e.key === 'Escape') close(); };
        document.addEventListener('keydown', onKey);
        x.addEventListener('click', close);
        cancel.addEventListener('click', close);
        mask.addEventListener('click', function (e) { if (e.target === mask) close(); });
        ok.addEventListener('click', function () { close(); if (onOk) onOk(); });
    }

    function FlowApp(root) {
        var self = this;
        this.root = root;
        this.roles = [];
        this.skills = []; // 启用技能目录（节点 skill_codes 覆盖勾选）
        this.models = [];
        this.flows = [];
        this.flowId = 0;
        this.flowVersion = 0;
        this.nodes = []; // {node_key, role_id, skill_codes?, prompt_override, label, x, y, expanded}
        this.running = false;
        // SSE 流事件即时节点状态（本窗口运行）node_key → running|done|error；
        // deriveNodeBadge 作为 DB 轮询未覆盖时的回退
        this._sseNodeState = {};
        this._edgeRaf = 0;
        // 画布会话抽屉：{sessionId, mode: build|assist|task|dispatch|optimize, nodeKey, nodeLabel, flowId, busy}
        this.chat = { sessionId: 0, mode: '', nodeKey: '', flowId: 0, busy: false };
        this.savedSig = '';
        this.savedMetaSig = '';
        // 画布自动保存：变更防抖落库，保证节点助手/派单按 node_key 引用服务端 graph 必中
        this._autoSaveTimer = null;
        this._autoSavePromise = null;
        this._autoSaveAgain = false;
        this._pollTimer = null;
        // 运行直播（DB 轮询驱动，覆盖定时/他会话/刷新页面后恢复）：
        // liveNodeInfo: node_key → {status,input_summary,started_time,output,duration_ms}
        this.liveNodeInfo = {};
        this._liveRunId = 0;
        this._liveActive = false;
        this._liveRunStatus = '';
        // 流程列表手风琴：flow_id → 展开态；产物抽屉：_delFlowId 当前展示的流程
        this._accOpen = {};
        this._delFlowId = 0;
        // 画布异常数据：node_key → anomaly（文件锁 30min 双节点标记，并入徽章阻塞态）；locks = 本流程持锁文件
        this.anomalies = {};
        this.locks = [];
        // 状态徽章 DOM 引用：node_key → badge el
        this.nodeBadgeEls = {};
        // 节点观察抽屉当前状态（三 tab：执行 exec/产物 deliverables/异常 errors）
        this.inspect = { nodeKey: '', tab: 'exec', sessions: [], deliverables: [], nodeRuns: [], errors: [] };
        // 面板状态：expanded | collapsed | hidden（默认按断点在 boot 时定）
        this.chatPanelState = 'expanded';
        // 用户手动设置的折叠状态（持久化 localStorage）——优先级高于断点默认
        // _userPanelChoice 仅记录用户显式选择（'expanded'/'collapsed'），null = 未设置 → 各断点用默认值
        this._userPanelChoice = null;
        try {
            var savedState = window.localStorage.getItem('afChatState');
            if (savedState === 'collapsed' || savedState === 'expanded') {
                this.chatPanelState = savedState;
                this._userPanelChoice = savedState;
            }
        } catch (e) {}
        // 用户拖拽宽度（持久化 localStorage.afChatW）
        try {
            var savedW = parseInt(window.localStorage.getItem('afChatW') || '0', 10);
            if (savedW >= 280 && savedW <= 640) {
                this._chatWidth = savedW;
            }
        } catch (e) {}
        // OPS 模式：管理列表始终可见，点行下方异步展开画布详情（无模式切换）
        this._mgScope = 'all';
        this._mgState = '';
        this._mgSearch = '';
        this._mgSort = 'updated';
        // 列表分页状态（每页条数按列表定，页码变更只触发局部重绘）
        this._mgPage = 1;
        this._runsPage = 0;
        this._accPage = {};
        this._delPage = 1;
        // 画布缩放：CSS zoom 作用于 .af-world（坐标系不变，视觉缩放）
        this.zoom = 1;
        // BUG-309：用户是否已有明确缩放偏好——无偏好时窄屏 openFlow 走 fit-to-nodes 自适应
        this._hasSavedZoom = false;
        try {
            var savedZoom = parseFloat(window.localStorage.getItem('afZoom') || '1');
            if (savedZoom >= 0.3 && savedZoom <= 2.5) {
                this.zoom = savedZoom;
                this._hasSavedZoom = window.localStorage.getItem('afZoom') !== null;
            }
        } catch (e) {}
        // 全屏编排模式：隐藏左栏/管理列表，画布占满主区，右侧仍是智能体面板
        this._focusMode = false;

        this.$stage = root.querySelector('#flowNodes');
        this.$world = root.querySelector('#flowWorld');
        this.$edges = root.querySelector('#flowEdges');
        this.$empty = root.querySelector('#flowEmpty');
        this.$name = root.querySelector('#flowName');
        this.$desc = root.querySelector('#flowDesc');
        this.$status = root.querySelector('#flowStatus');
        this.$project = root.querySelector('#flowProject');
        this.$leadRole = root.querySelector('#flowLeadRole');
        this.$statusChip = root.querySelector('#flowStatusChip');
        this.$meta = root.querySelector('#flowMeta');
        this.$input = root.querySelector('#flowInput');
        this.$run = root.querySelector('#flowRunBtn');
        this.$log = root.querySelector('#flowRunLog');
        this.$runs = root.querySelector('#flowRuns');
        // 画布会话抽屉
        this.$chat = root.querySelector('#afChat');
        this.$chatTitle = root.querySelector('#afChatTitle');
        this.$chatMode = root.querySelector('#afChatMode');
        this.$chatMsgs = root.querySelector('#afChatMsgs');
        this.$chatHint = root.querySelector('#afChatHint');
        this.$chatInput = root.querySelector('#afChatInput');
        this.$chatSend = root.querySelector('#afChatSend');
        this.$chatModel = root.querySelector('#afChatModel');
        this.$chatMic = root.querySelector('#afChatMic');
        this.$chatModelBar = root.querySelector('#afChatModelBar');
        this.$chatWorkbench = root.querySelector('#afChatWorkbench');
        this.$chatClose = root.querySelector('#afChatClose');
        this.$canvasStale = root.querySelector('#afCanvasStale');
        // 新增：面板三态 / mode Tab / context / once / collapsed-bar / resizer / invoke
        this.$chatResizer = root.querySelector('#afChatResizer');
        this.$chatCollapsedBar = root.querySelector('#afChatCollapsedBar');
        this.$chatExpandBtn = root.querySelector('#afChatExpandBtn');
        this.$chatModeDot = root.querySelector('#afChatModeDot');
        this.$chatTabs = root.querySelector('#afChatTabs');
        this.$chatContext = root.querySelector('#afChatContext');
        this.$chatContextName = root.querySelector('#afChatContextName');
        this.$chatContextClear = root.querySelector('#afChatContextClear');
        this.$chatOnce = root.querySelector('#afChatOnce');
        this.$chatOnceText = root.querySelector('#afChatOnceText');
        // live 模式：实例 chip 行 + 运行状态灯
        this.$chatLiveBar = root.querySelector('#afChatLiveBar');
        this.$chatLiveChips = root.querySelector('#afChatLiveChips');
        this.$chatLiveStatus = root.querySelector('#afChatLiveStatus');
        this.$chatInvoke = root.querySelector('#afChatInvoke');
        // 节点观察抽屉
        this.$inspect = root.querySelector('#afNodeInspect');
        this.$inspectBackdrop = root.querySelector('#afInspectBackdrop');
        this.$inspectAvatar = root.querySelector('#afInspectAvatar');
        this.$inspectTitle = root.querySelector('#afInspectTitle');
        this.$inspectSubtitle = root.querySelector('#afInspectSubtitle');
        this.$inspectClose = root.querySelector('#afInspectClose');
        this.$inspectList = root.querySelector('#afInspectList');
        this.$inspectCountExec = root.querySelector('#afInspectCountExec');
        this.$inspectCountDlv = root.querySelector('#afInspectCountDlv');
        this.$inspectCountErr = root.querySelector('#afInspectCountErr');
        this.$inspectActionChat = root.querySelector('#afInspectActionChat');
        this.$inspectActionAssist = root.querySelector('#afInspectActionAssist');
        this.$app = root;

        // OPS 管理列表：元素引用与事件（列表始终可见，点行异步展开详情画布）
        this.$manage = root.querySelector('#flowManage');
        this.$mgRows = root.querySelector('#mgRows');
        this.$mgScope = root.querySelector('#mgScope');
        this.$mgState = root.querySelector('#mgState');
        this.$mgSearch = root.querySelector('#mgSearch');
        this.$mgSort = root.querySelector('#mgSort');
        this.$mgCount = root.querySelector('#mgCount');
        this.$projectTree = root.querySelector('#afProjectTree');
        this.$detail = root.querySelector('#flowDetail');
        this.$detailTitle = root.querySelector('#flowDetailTitle');
        this.$main = root.querySelector('.af-main') || document.querySelector('.af-main');
        // 详情原位：行内展开时会把同一 DOM 移到被点记录下；重绘列表前先停回这里，避免被 innerHTML 销毁
        this._detailHomeParent = this.$detail ? this.$detail.parentNode : null;
        this._detailHomeNext = this.$detail ? this.$detail.nextSibling : null;
        if (this.$mgScope) {
            this.$mgScope.addEventListener('change', function () {
                self._mgScope = self.$mgScope.value || 'all';
                self._mgPage = 1;
                self.renderManage();
            });
        }
        if (this.$mgState) {
            this.$mgState.addEventListener('change', function () {
                self._mgState = self.$mgState.value || '';
                self._mgPage = 1;
                self.renderManage();
            });
        }
        if (this.$mgSearch) {
            this.$mgSearch.addEventListener('input', function () {
                self._mgSearch = (self.$mgSearch.value || '').trim().toLowerCase();
                self._mgPage = 1;
                self.renderManage();
            });
        }
        if (this.$mgSort) {
            this.$mgSort.addEventListener('change', function () {
                self._mgSort = self.$mgSort.value || 'updated';
                self._mgPage = 1;
                self.renderManage();
            });
        }
        if (this.$mgRows) {
            this.$mgRows.addEventListener('click', this.onManageClick.bind(this));
        }
        if (this.$projectTree) {
            this.$projectTree.addEventListener('click', function (e) {
                var item = e.target.closest('.af-tree-item');
                if (!item) return;
                self.setMgScope(item.dataset.scope || 'all');
            });
        }
        var detailClose = root.querySelector('#flowDetailClose');
        if (detailClose) {
            detailClose.addEventListener('click', function () { self.hideDetail(); });
        }
        // 全屏编排模式 toggle（详情 head）
        this.$focusBtn = root.querySelector('#flowFocusBtn');
        if (this.$focusBtn) {
            this.$focusBtn.addEventListener('click', function () {
                self.setFocusMode(!self._focusMode);
            });
        }
        // 全屏运行面板：胶囊召出 / 面板内收起
        this.$runDock = root.querySelector('#afRunDock');
        this.$runPanel = root.querySelector('#afRunPanel');
        var runFold = root.querySelector('#afRunFold');
        if (this.$runDock) {
            this.$runDock.addEventListener('click', function (e) {
                e.stopPropagation();
                self.setRunPanelOpen(true);
            });
        }
        if (runFold) {
            runFold.addEventListener('click', function (e) {
                e.stopPropagation();
                self.setRunPanelOpen(false);
            });
        }
        // 原生全屏退出（ESC 被浏览器接管）时同步退出专注模式
        document.addEventListener('fullscreenchange', function () {
            if (!document.fullscreenElement && self._focusMode && self._nativeFs) {
                self._nativeFs = false;
                self.setFocusMode(false);
            }
        });
        // 画布缩放控制条（绝对定位在 stage 左上角）
        this.$zoomOut = root.querySelector('#afZoomOut');
        this.$zoomIn = root.querySelector('#afZoomIn');
        this.$zoomReset = root.querySelector('#afZoomReset');
        if (this.$zoomOut) this.$zoomOut.addEventListener('click', function () { self.setZoom(self.zoom - 0.2); });
        if (this.$zoomIn) this.$zoomIn.addEventListener('click', function () { self.setZoom(self.zoom + 0.2); });
        if (this.$zoomReset) {
            this.$zoomReset.addEventListener('click', function () { self.setZoom(1); });
        }
        // BUG-37：撤销/重做按钮——键盘快捷键的可视化入口，栈空禁用
        this.$undoBtn = root.querySelector('#afUndoBtn');
        this.$redoBtn = root.querySelector('#afRedoBtn');
        if (this.$undoBtn) this.$undoBtn.addEventListener('click', function () { self.undo(); });
        if (this.$redoBtn) this.$redoBtn.addEventListener('click', function () { self.redo(); });
        // Ctrl/Cmd + wheel 缩放画布（原生 pinch 手势也映射 ctrlKey=true）
        if (this.$stage) {
            this.$stage.addEventListener('wheel', function (e) {
                if (!e.ctrlKey && !e.metaKey) return;
                e.preventDefault();
                var delta = (e.deltaY || 0) > 0 ? -0.12 : 0.12;
                self.setZoom(self.zoom + delta);
            }, { passive: false });
        }
        // ESC 退出全屏编排（与观察抽屉并存：抽屉开时优先关抽屉）
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            if (self._focusMode) self.setFocusMode(false);
        });
        // Ctrl/Cmd+Z 撤销、Ctrl/Cmd+Shift+Z / Ctrl+Y 重做（本地快照栈）
        document.addEventListener('keydown', function (e) {
            if (!(e.ctrlKey || e.metaKey)) return;
            var k = (e.key || '').toLowerCase();
            // 输入框/文本域内不拦截——让浏览器原生 undo 生效
            var t = e.target;
            if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.isContentEditable)) return;
            if (k === 'z' && !e.shiftKey) {
                e.preventDefault();
                self.undo();
            } else if ((k === 'z' && e.shiftKey) || k === 'y') {
                e.preventDefault();
                self.redo();
            }
        });
        // 空格+拖拽 / 中键拖拽 平移画布（原生 overflow:auto 滚动容器）
        var spaceDown = false, panning = false, panStartX = 0, panStartY = 0, panScrollL = 0, panScrollT = 0;
        document.addEventListener('keydown', function (e) {
            if (e.code === 'Space' && !spaceDown) {
                var t = e.target;
                if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.isContentEditable)) return;
                spaceDown = true;
                if (self.$stage) self.$stage.style.cursor = 'grab';
                e.preventDefault();
            }
        });
        document.addEventListener('keyup', function (e) {
            if (e.code === 'Space') {
                spaceDown = false;
                if (self.$stage) self.$stage.style.cursor = '';
            }
        });
        if (self.$stage) {
            self.$stage.addEventListener('pointerdown', function (e) {
                // 中键（button=1）或 空格+左键 → 平移
                if (e.button === 1 || (e.button === 0 && spaceDown)) {
                    panning = true;
                    panStartX = e.clientX; panStartY = e.clientY;
                    panScrollL = self.$stage.scrollLeft; panScrollT = self.$stage.scrollTop;
                    self.$stage.style.cursor = 'grabbing';
                    self.$stage.setPointerCapture(e.pointerId);
                    e.preventDefault();
                }
            });
            self.$stage.addEventListener('pointermove', function (e) {
                if (!panning) return;
                self.$stage.scrollLeft = panScrollL - (e.clientX - panStartX);
                self.$stage.scrollTop = panScrollT - (e.clientY - panStartY);
            });
            var endPan = function () {
                panning = false;
                if (self.$stage) self.$stage.style.cursor = spaceDown ? 'grab' : '';
            };
            self.$stage.addEventListener('pointerup', endPan);
            self.$stage.addEventListener('pointercancel', endPan);
        }

        root.querySelector('#flowNewBtn').addEventListener('click', function () {
            self.guardSwitch(function () { this.showTemplateRecommendModal(); });
        });
        root.querySelector('#flowSaveBtn').addEventListener('click', this.save.bind(this));
        root.querySelector('#flowArrangeBtn').addEventListener('click', this.autoLayout.bind(this));
        var lintBtn = root.querySelector('#flowLintBtn');
        if (lintBtn) lintBtn.addEventListener('click', this.lintFlow.bind(this));
        var aiBtn = root.querySelector('#flowAiBtn');
        if (aiBtn) aiBtn.addEventListener('click', this.aiGenerate.bind(this));
        var dupBtn = root.querySelector('#flowDupBtn');
        if (dupBtn) dupBtn.addEventListener('click', this.duplicateFlow.bind(this));
        var expBtn = root.querySelector('#flowExportBtn');
        if (expBtn) expBtn.addEventListener('click', this.exportFlow.bind(this));
        var impBtn = root.querySelector('#flowImportBtn');
        if (impBtn) impBtn.addEventListener('click', this.importFlow.bind(this));
        var shareBtn = root.querySelector('#flowShareBtn');
        if (shareBtn) shareBtn.addEventListener('click', this.shareFlow.bind(this));
        var urlBtn = root.querySelector('#flowUrlBtn');
        if (urlBtn) urlBtn.addEventListener('click', this.installFromUrl.bind(this));
        // BUG-309：二级收纳 toggle——窄屏折叠低频编排动作，宽屏 CSS 隐藏此钮
        var moreToggle = root.querySelector('#flowMoreToggle');
        var moreGroup = root.querySelector('#flowMoreGroup');
        if (moreToggle && moreGroup) {
            moreToggle.addEventListener('click', function () {
                var open = moreGroup.classList.toggle('open');
                moreToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                moreToggle.textContent = open ? '收起 ▴' : '更多 ▾';
            });
        }
        this.$run.addEventListener('click', this.runFlow.bind(this));
        this.$runs.addEventListener('click', this.onRunClick.bind(this));
        this.$status.addEventListener('change', this.renderStatusChip.bind(this));
        if (this.$chatSend) this.$chatSend.addEventListener('click', this.sendChat.bind(this));
        // 输入框回车不发送（用户明确要求：只能点击发送按钮），Enter 即换行
        if (this.$chatClose) this.$chatClose.addEventListener('click', this.closeChat.bind(this));
        // 产物管理抽屉
        this.$delBtn = root.querySelector('#flowDeliverablesBtn');
        this.$del = root.querySelector('#afDeliverables');
        this.$delTitle = root.querySelector('#afDelTitle');
        this.$delSub = root.querySelector('#afDelSub');
        this.$delList = root.querySelector('#afDelList');
        this.$delClose = root.querySelector('#afDelClose');
        if (this.$delBtn) this.$delBtn.addEventListener('click', this.toggleDeliverables.bind(this));
        if (this.$delClose) this.$delClose.addEventListener('click', this.closeDeliverables.bind(this));
        this.initVoiceInput();
        this.initChatPanel();
        if (this.$chatWorkbench) this.$chatWorkbench.addEventListener('click', this.openChatWorkbench.bind(this));
        if (this.$canvasStale) this.$canvasStale.addEventListener('click', function () {
            if (this.flowId > 0) this.openFlow(this.flowId);
        }.bind(this));
        // 自动保存触发点：节点表单域（$world 内全部 input/change 冒泡）+ 顶栏名称/描述
        this.$world.addEventListener('input', this.queueAutoSave.bind(this));
        this.$world.addEventListener('change', this.queueAutoSave.bind(this));
        if (this.$name) this.$name.addEventListener('input', this.queueAutoSave.bind(this));
        if (this.$desc) this.$desc.addEventListener('input', this.queueAutoSave.bind(this));
        /* BUG-281：文本编辑 undo 盲区——快照只入结构性操作（增删移/拖拽），
           在节点 textarea 里编辑十分钟再 Ctrl+Z 会静默跨过大片输入回滚到上个结构快照
           （数据丢失伪装成 undo）。修法：focusin 抓编辑前快照，首次 input 入栈一次
           （一次聚焦编辑=一步 undo，与拖拽 pointerdown 预存同构）；
           sig 去抖天然防连击重复入栈。输入框内 Ctrl+Z 仍走浏览器原生（keydown 已豁免）。 */
        var editSnap = function (target) {
            if (!target || !(target.tagName === 'TEXTAREA' || target.tagName === 'INPUT')) return;
            self._preEditSnap = JSON.stringify(self.nodes);
        };
        this.$world.addEventListener('focusin', function (e) { editSnap(e.target); });
        this.$world.addEventListener('input', function (e) {
            if (!self._preEditSnap) return;
            var t = e.target;
            if (!t || !(t.tagName === 'TEXTAREA' || t.tagName === 'INPUT')) return;
            self._pushUndo(self._preEditSnap);
            self._preEditSnap = null;
        });
        // 项目绑定同样自动落库：派单/节点任务依赖 project_id，不能等手动保存；
        // 项目切换还要重拉角色目录（项目私有角色随项目过滤）
        if (this.$project) this.$project.addEventListener('change', function () {
            self.queueAutoSave();
            self.loadRoles();
        });
        // 牵头角色变更即时落库（与 project 同口径：流程级巡检执行者，不等手动保存）
        if (this.$leadRole) this.$leadRole.addEventListener('change', function () {
            self.queueAutoSave();
        });
        this.savedMetaSig = this.metaSig();

        // 默认落地 = OPS 管理列表（详情画布隐藏）；深链 flow_id/分享安装经 openFlow 自动展开详情
        this.applyZoom();
        this.init();
        try {
            var qs = new URLSearchParams(window.location.search);
            var shareToken = qs.get('share') || qs.get('share_token');
            if (shareToken) {
                // 分享链接落地：按令牌安装一份 draft 副本并打开
                var self2 = this;
                apiPost(API + '/import-url', { url: window.location.href }).then(function (res) {
                    if (res && res.success && res.data && res.data.flow_id) {
                        // BUG-34：分享落地安装成功零确认——用户不知道「装了一份副本」发生了什么
                        notify('' + (res.msg || '分享流程已安装为草稿副本'), 'success');
                        /* BUG-287f：安装成功后立即摘掉 URL 里的 share 令牌——否则令牌永留地址栏，
                           用户刷新页面/复制转发当前链接，每次落地都会再装一份重复 draft 副本。
                           摘掉后深链转为 flow_id 语义，刷新只是重开同一副本。 */
                        try {
                            var cleanQs = new URLSearchParams(window.location.search);
                            cleanQs.delete('share');
                            cleanQs.delete('share_token');
                            cleanQs.set('flow_id', String(res.data.flow_id));
                            var cleanUrl = window.location.pathname + '?' + cleanQs.toString() + window.location.hash;
                            window.history.replaceState(null, '', cleanUrl);
                        } catch (e) {}
                        self2.init();
                        self2.guardSwitch(function () { this.openFlow(res.data.flow_id); });
                    } else {
                        notify((res && res.msg) || '分享流程安装失败');
                    }
                }).catch(function () {
                    // BUG-287f：网络级失败（断网/502/超时）原路径静默吞——零反馈死等。出声。
                    notify('分享流程安装失败：网络错误，请检查网络后刷新重试');
                });
                return;
            }
            var fid = parseInt(qs.get('flow_id') || '0', 10);
            // 深链节点高亮：从会话「返回流程」带来 node_key，流程打开后定位闪示
            this._deepNodeKey = (qs.get('node_key') || '').trim();
            if (fid > 0) {
                this.openFlow(fid);
                // 刷新/深链落地：恢复该流程上次的画布会话历史（会话按 flow+mode 确定性复用，不新建）
                this.restoreCanvasChat(fid);
            }
        } catch (e) {}
    }

    /* ---------- 数据 ---------- */

    /* ---------- 执行模式徽标：服务器 / 脱壳 ----------
       与聊天页共用 localStorage 键 ac.execMode：任一页切换，另一页（storage 事件）即时跟随。
       server = 回合由服务端 AgentEngine 执行；detached = 回合由客户机 worker 执行。 */
    FlowApp.prototype.initExecMode = function () {
        var self = this;
        this.execMode = 'detached';
        try {
            this.execMode = localStorage.getItem('ac.execMode') === 'server' ? 'server' : 'detached';
        } catch (e) {}
        this.$execMode = document.getElementById('afExecMode');
        if (!this.$execMode) return;
        this.renderExecMode();
        var toggle = function () {
            self.execMode = self.execMode === 'detached' ? 'server' : 'detached';
            try { localStorage.setItem('ac.execMode', self.execMode); } catch (e) {}
            self.renderExecMode();
        };
        this.$execMode.addEventListener('click', toggle);
        this.$execMode.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); toggle(); }
        });
        window.addEventListener('storage', function (ev) {
            if (ev.key !== 'ac.execMode') return;
            self.execMode = ev.newValue === 'detached' ? 'detached' : 'server';
            self.renderExecMode();
        });
    };

    FlowApp.prototype.renderExecMode = function () {
        if (!this.$execMode) return;
        var detached = this.execMode === 'detached';
        this.$execMode.textContent = detached ? '⚡ 脱壳模式' : '☁ 服务器模式';
        this.$execMode.dataset.mode = detached ? 'detached' : 'server';
        this.$execMode.title = detached
            ? '脱壳模式：回合在客户机 worker 执行，服务端只记录与控制（点击切回服务器模式）'
            : '服务器模式：回合由服务端智能体执行（点击切换脱壳模式）';
        this.syncDetachedNodeWorkers();
    };

    /* ---------- 脱壳流程节点 worker 守护（2026-12-13） ----------
       定罪背景：detached-worker.mjs 的 runNodeTurn 实现完整但从未有调用者——
       脱壳节点执行缺浏览器消费侧，队列回合 90s 宽限后全部 no_worker 回退服务器。
       本守护在画布页开着且模式=脱壳时，为当前流程每个节点渠道常驻一个
       detached-node-thread.js worker（握手 work_channel=<prefix>flow-node-<key>），
       循环认领执行；切服务器模式/关页即终结（worker 是页面线程）。
       渠道前缀取自 detached manifest 的 channel_prefix（服务端签名下发，与
       FlowRunner::detachedChannelPrefix 同源）。 */
    FlowApp.prototype.syncDetachedNodeWorkers = function () {
        var self = this;
        var want = this.execMode === 'detached';
        this._nodeWorkers = this._nodeWorkers || {};
        if (!want) {
            Object.keys(this._nodeWorkers).forEach(function (k) {
                try { self._nodeWorkers[k].terminate(); } catch (e) {}
                delete self._nodeWorkers[k];
            });
            return;
        }
        var nodes = (this.nodes || []).filter(function (n) { return n.node_key; });
        if (!nodes.length) return;
        var spawnAll = function (prefix) {
            nodes.forEach(function (n) {
                if (self._nodeWorkers[n.node_key]) return;
                var worker;
                try {
                    worker = new Worker('/Weline/Agent/view/statics/js/detached-node-thread.js?v=' + Date.now(), { type: 'module' });
                } catch (e) { return; }
                worker.onerror = function () {
                    try { worker.terminate(); } catch (e2) {}
                    if (self._nodeWorkers[n.node_key] === worker) delete self._nodeWorkers[n.node_key];
                };
                self._nodeWorkers[n.node_key] = worker;
                worker.postMessage({
                    baseUrl: window.location.origin,
                    projectId: self.projectId || 0,
                    sessionId: 0,
                    nodeKey: n.node_key,
                    channel: (prefix || '') + 'flow-node-' + n.node_key,
                });
            });
        };
        if (this._detachedChannelPrefix !== undefined) {
            spawnAll(this._detachedChannelPrefix);
            return;
        }
        // 首取 manifest 缓存渠道前缀；失败按空前缀 spawn（服务端默认空前缀，概率匹配）。
        apiGet('/agent/api/v1/detached/manifest').then(function (res) {
            var prefix = '';
            try {
                var claims = JSON.parse((res && res.data && res.data.manifest) || '{}');
                prefix = claims.channel_prefix || '';
            } catch (e) {}
            self._detachedChannelPrefix = prefix;
            spawnAll(prefix);
        }).catch(function () {
            self._detachedChannelPrefix = '';
            spawnAll('');
        });
    };

    FlowApp.prototype.init = function () {
        var self = this;
        this.initExecMode();
        this.projects = [];
        Promise.all([
            apiGetRetry(API + '/agents').catch(function () { return null; }),
            apiGetRetry(API + '/flows').catch(function () { return null; }),
            apiGetRetry(API + '/models').catch(function () { return null; }),
            apiGetRetry('/agent/api/v1/project/projects').catch(function () { return null; }),
            apiGetRetry(API + '/skills').catch(function () { return null; }),
        ]).then(function (res) {
            var agentsRes = res[0], flowsRes = res[1], modelsRes = res[2], projectsRes = res[3], skillsRes = res[4];
            if (agentsRes && agentsRes.success) self.agents = (agentsRes.data && agentsRes.data.agents) || [];
            if (skillsRes && skillsRes.success) self.skills = (skillsRes.data && skillsRes.data.skills) || [];
            if (projectsRes && projectsRes.success) {
                self.projects = (projectsRes.data && (projectsRes.data.list || projectsRes.data.projects)) || [];
                self.fillProjectSelect();
                self.fillMgScope();
                self.renderProjectTree();
            }
            if (modelsRes && modelsRes.success) {
                self.models = (modelsRes.data && modelsRes.data.models) || [];
                // 已渲染的节点模型选择器/画布会话选择器同步全量目录
                (self._wmpPickers || []).forEach(function (p) { try { p.refresh(self.models); } catch (e) {} });
                if (self.chatModelPicker) { try { self.chatModelPicker.refresh(self.models); } catch (e) {} }
                // 画布会话模型栏冷启动空壳修复：fillChatModelSelect 此前只在 openChat 触发，
                // 用户未发消息前模型栏永远是空下拉（零选项零文案）——首屏即填充「自动 · 服务端推荐」
                try { self.fillChatModelSelect(); } catch (e) {}
            }
            if (flowsRes && flowsRes.success) {
                self.flows = (flowsRes.data && flowsRes.data.flows) || [];
                self.renderProjectTree();
                self.renderManage();
            } else {
                // 仅列表腿最终失败才整页提示——其余腿降级空目录不拖垮列表（2026-12-08）
                notify('流程列表加载失败（网络错误或会话过期），请刷新页面重试');
            }
            self.loadRoles();
        }).catch(function () {
            // BUG-281：初始化目录加载失败空吞=页面永久空壳假健康（与 BUG-280 服务端同族）。
            // 至少给出可见信号+重试出路，不让用户对着空画布猜。
            notify('画布初始化数据加载失败（网络错误或会话过期），请刷新页面重试');
        });
    };

    /* 角色目录按流程项目过滤：project_id=0 → 全局+全部项目私有；
       project_id>0 → 全局 + 该项目私有（私有角色不外泄） */
    FlowApp.prototype.loadRoles = function () {
        var self = this;
        var pid = this.$project ? (parseInt(this.$project.value, 10) || 0) : 0;
        return apiGet(API + '/roles?project_id=' + pid).then(function (res) {
            if (res && res.success) {
                self.roles = (res.data && res.data.roles) || [];
                // 牵头角色下拉与角色目录同源刷新（保留当前选中值）
                if (self.$leadRole) {
                    // openFlow 回填可能早于角色目录加载——_pendingLeadRole 优先消费
                    var curLead = self._pendingLeadRole || self.$leadRole.value || '0';
                    self.$leadRole.innerHTML = '<option value="0">牵头：自动（末节点角色）</option>';
                    self.roles.forEach(function (r) {
                        var opt = document.createElement('option');
                        opt.value = String(r.role_id);
                        opt.textContent = '牵头：' + (r.name || ('#' + r.role_id));
                        self.$leadRole.appendChild(opt);
                    });
                    self.$leadRole.value = curLead;
                    self._pendingLeadRole = null;
                }
                // 角色目录变化会重建节点卡片——expanded 是用户正在编辑的临时态，
                // 切项目/切角色过滤不应打断；与 openFlow 一致先快照再恢复
                var expMap = {};
                (self.nodes || []).forEach(function (n) { if (n.expanded) expMap[n.node_key] = 1; });
                self.renderCanvas();
                if (Object.keys(expMap).length) {
                    self.nodes.forEach(function (n) {
                        if (expMap[n.node_key]) n.expanded = true;
                    });
                    self.renderCanvas();
                }
            }
        }).catch(function () {
            // BUG-281：角色目录加载失败空吞——节点角色选择器全空，
            // 用户看到「未选择角色」校验错误却无从知晓是加载失败。
            notify('角色目录加载失败，节点角色选择不可用——请刷新页面重试');
        });
    };

    FlowApp.prototype.roleName = function (roleId) {
        var r = this.roles.find(function (x) { return x.role_id === roleId; });
        return r ? (r.name + ' (' + r.code + ')') : ('#' + roleId);
    };

    FlowApp.prototype.rolePrompt = function (roleId) {
        var r = this.roles.find(function (x) { return x.role_id === roleId; });
        return r ? (r.system_prompt || '') : '';
    };

    FlowApp.prototype.roleSkills = function (roleId) {
        var r = this.roles.find(function (x) { return x.role_id === roleId; });
        return (r && Array.isArray(r.skills)) ? r.skills.slice() : [];
    };

    FlowApp.prototype.normalizeSkillCodes = function (raw) {
        if (!Array.isArray(raw)) return [];
        var out = [];
        raw.forEach(function (c) {
            var s = String(c || '').trim().toLowerCase();
            if (s && out.indexOf(s) < 0) out.push(s);
        });
        return out;
    };

    FlowApp.prototype._skillOverrideHint = function (node) {
        var n = (node && Array.isArray(node.skill_codes)) ? node.skill_codes.length : 0;
        if (n > 0) {
            return '已覆盖 ' + n + ' 个技能（运行时以此清单为准，不再并集角色默认）';
        }
        var rs = this.roleSkills(node && node.role_id);
        return '留空=角色默认（' + rs.length + ' 个）。勾选后覆盖角色工具面。';
    };

    FlowApp.prototype.flowName = function (flowId) {
        var f = this.flows.find(function (x) { return x.flow_id === flowId; });
        return f ? (f.name || ('#' + flowId)) : ('#' + flowId);
    };

    /* 项目下拉：派单/节点任务要求流程绑定项目（project_id>0） */
    FlowApp.prototype.fillProjectSelect = function () {
        var sel = this.$project;
        if (!sel) return;
        var cur = sel.value;
        sel.innerHTML = '';
        var opt0 = document.createElement('option');
        opt0.value = '0'; opt0.textContent = '未绑定项目';
        sel.appendChild(opt0);
        (this.projects || []).forEach(function (p) {
            var opt = document.createElement('option');
            opt.value = String(p.project_id || p.id || '');
            opt.textContent = p.name || opt.value;
            sel.appendChild(opt);
        });
        // 当前流程项目不在列表（已删项目等）：补一个占位项避免选中态丢失
        var want = (this.projectId !== undefined && this.projectId !== null)
            ? String(this.projectId) : (cur || '0');
        if (want !== '0' && !sel.querySelector('option[value="' + want + '"]')) {
            var optX = document.createElement('option');
            optX.value = want; optX.textContent = '项目 #' + want;
            sel.appendChild(optX);
        }
        sel.value = want;
    };

    FlowApp.prototype.renderStatusChip = function () {
        if (!this.$statusChip) return;
        var map = { draft: '草稿', active: '启用', paused: '暂停', disabled: '停用' };
        var s = this.$status.value || 'draft';
        // 附版本号，避免与状态下拉框显示完全重复
        var ver = this.flowVersion ? (' · v' + this.flowVersion) : '';
        this.$statusChip.textContent = (map[s] || s) + ver;
        this.$statusChip.dataset.s = s === 'active' ? 'active' : (s === 'disabled' ? 'disabled' : (s === 'paused' ? 'paused' : ''));
    };

    /* 模板实例徽标：source_template_id>0 显示「模板继承」；
       has_unresolved_vars=1 追加「待补全变量」警示。挂在 flowMeta 后。 */
    FlowApp.prototype.paintTemplateBadge = function () {
        if (!this.$meta) return;
        var old = this.$meta.parentNode && this.$meta.parentNode.querySelector('.af-tpl-badge');
        if (old) old.remove();
        if (!this.sourceTemplateId && !this.hasUnresolvedVars) return;
        var badge = el('span', 'af-status-chip af-tpl-badge' + (this.hasUnresolvedVars ? ' af-tpl-badge-warn' : ''));
        badge.textContent = this.hasUnresolvedVars ? '模板继承 · 待补全变量' : '模板继承';
        badge.title = this.hasUnresolvedVars
            ? '该流程由系统模板生成，存在未解析 {变量} 占位符——补全前不能运行，也不能复制'
            : '该流程由系统模板继承生成——禁止手动复制，请通过模板继承创建新流程';
        this.$meta.parentNode.insertBefore(badge, this.$meta.nextSibling);
    };

    /* 扫描 graph 节点文本中的 {var} 占位符 ∪ 服务端下发的 unresolved_vars，
       返回未覆盖变量名列表。服务端名单优先——OPC 模板的声明 vars（domain/
       local_path 等）不进 graph 文本，纯前端扫描永远扫不到。 */
    FlowApp.prototype._scanUnresolvedVars = function (flowData) {
        var vars = (flowData && flowData.vars_json) || {};
        if (typeof vars === 'string') { try { vars = JSON.parse(vars); } catch (e) { vars = {}; } }
        var nodes = (flowData && flowData.graph && flowData.graph.nodes) || [];
        var found = {};
        var re = /\{([a-zA-Z_][a-zA-Z0-9_.-]*)\}/g;
        nodes.forEach(function (n) {
            ['prompt_override', 'output_contract', 'description', 'label'].forEach(function (k) {
                var t = n[k];
                if (typeof t !== 'string' || !t) return;
                var m;
                while ((m = re.exec(t)) !== null) {
                    if (vars[m[1]] === undefined) found[m[1]] = true;
                }
            });
        });
        // 服务端名单（含模板声明 vars/params 中仍缺值的键）
        var serverList = (flowData && flowData.unresolved_vars) || [];
        if (typeof serverList === 'string') { try { serverList = JSON.parse(serverList); } catch (e) { serverList = []; } }
        if (Array.isArray(serverList)) {
            serverList.forEach(function (v) { if (typeof v === 'string' && v) found[v] = true; });
        }
        return Object.keys(found);
    };

    FlowApp.prototype.projectName = function (pid) {
        if (!pid) return '未绑定项目';
        var p = (this.projects || []).find(function (x) { return (x.project_id || x.id) === pid; });
        return p ? (p.name || ('#' + pid)) : ('项目 #' + pid);
    };

    /* ---------- OPS 模式详情显隐：列表始终可见，详情插到被点记录正下方 ---------- */

    /* BUG-38 根因：mount/park 把详情容器插拔 DOM 时，浏览器对移动过的元素后代滚动位置全部清零。
       而自动保存成功响应每次都会触发 loadFlows→renderManage→mountDetailInline——
       用户在画布上的滚动位置被周期性重置（编排长流程时画布无故跳回起点）。
       插拔前快照所有滚动容器（含舞台/面板/详情内其他滚动区），插拔后恢复。 */
    FlowApp.prototype._snapshotDetailScrolls = function () {
        var snaps = [];
        if (!this.$detail) return snaps;
        var els = this.$detail.querySelectorAll('*');
        for (var i = 0; i < els.length; i++) {
            var el2 = els[i];
            if (el2.scrollLeft > 0 || el2.scrollTop > 0) {
                snaps.push({ el: el2, l: el2.scrollLeft, t: el2.scrollTop });
            }
        }
        return snaps;
    };
    FlowApp.prototype._restoreDetailScrolls = function (snaps) {
        (snaps || []).forEach(function (s) {
            try { s.el.scrollLeft = s.l; s.el.scrollTop = s.t; } catch (e) {}
        });
    };

    FlowApp.prototype.parkDetail = function () {
        if (!this.$detail || !this._detailHomeParent) return;
        if (this.$detail.parentNode !== this._detailHomeParent) {
            var snaps = this._snapshotDetailScrolls();
            this._detailHomeParent.insertBefore(this.$detail, this._detailHomeNext);
            this._restoreDetailScrolls(snaps);
        }
        this.$detail.classList.remove('af-detail-inline');
    };

    FlowApp.prototype.mountDetailInline = function () {
        if (!this.$detail || this.$detail.hidden || !this.$mgRows) return;
        var fid = parseInt(this.flowId, 10) || 0;
        if (!fid) {
            this.parkDetail();
            return;
        }
        var row = this.$mgRows.querySelector('.af-mg-row[data-flow-id="' + fid + '"]');
        if (!row) {
            this.parkDetail();
            return;
        }
        if (row.nextElementSibling !== this.$detail) {
            var snaps = this._snapshotDetailScrolls();
            row.parentNode.insertBefore(this.$detail, row.nextSibling);
            this._restoreDetailScrolls(snaps);
        }
        this.$detail.classList.add('af-detail-inline');
    };

    FlowApp.prototype.showDetail = function (title) {
        if (this.$detail) this.$detail.hidden = false;
        if (this.$main) this.$main.classList.add('detail-open');
        if (this.$detailTitle && title) this.$detailTitle.textContent = title;
        // 行高亮依赖 detail 已可见，openFlow 中 renderManage 先于 showDetail 执行，此处补一次
        this.renderManage();
        // 详情入视野：改为 scrollIntoView block:'nearest'——原 block:'start' 会把
        // 详情顶到视口顶部，用户正在看的列表行被推出屏幕，视线被打断。
        // 'nearest' 只在详情超出视口时才滚动最小距离，行还在则不滚
        if (this.$detail && this.$detail.scrollIntoView) {
            var d = this.$detail;
            setTimeout(function () { d.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }, 60);
        }
    };

    FlowApp.prototype.hideDetail = function () {
        if (this.$detail) this.$detail.hidden = true;
        this.parkDetail();
        if (this.$main) this.$main.classList.remove('detail-open');
        this.renderManage();
    };

    FlowApp.prototype.setMgScope = function (scope) {
        this._mgScope = scope || 'all';
        if (this.$mgScope) this.$mgScope.value = this._mgScope;
        this._mgPage = 1;
        this.renderProjectTree();
        this.renderManage();
    };

    /* 左侧组织/项目树：组织级与项目级流程一屏切换；项目按配置团队名可归组，当前先稳定按项目树展示 */
    FlowApp.prototype.renderProjectTree = function () {
        var self = this;
        if (!this.$projectTree) return;
        this.$projectTree.innerHTML = '';
        var flows = this.flows || [];
        var countFor = function (scope) {
            if (scope === 'all') return flows.length;
            if (scope === 'org') return flows.filter(function (f) { return (parseInt(f.project_id, 10) || 0) === 0; }).length;
            var pid = parseInt(String(scope).slice(1), 10) || 0;
            return flows.filter(function (f) { return (parseInt(f.project_id, 10) || 0) === pid; }).length;
        };
        var addItem = function (scope, label, cls) {
            var item = el('div', 'af-tree-item ' + (cls || '') + (self._mgScope === scope ? ' active' : ''));
            item.dataset.scope = scope;
            item.appendChild(el('span', '', label));
            item.appendChild(el('span', 'af-tree-count', countFor(scope)));
            self.$projectTree.appendChild(item);
        };
        addItem('all', '🌐 全部流程');
        addItem('org', '🏢 组织级流程');
        var projects = (this.projects || []).filter(function (p) { return parseInt(p.project_id || p.id || 0, 10) > 0; });
        if (!projects.length) {
            this.$projectTree.appendChild(el('div', 'af-tree-empty', '暂无项目'));
            return;
        }
        this.$projectTree.appendChild(el('div', 'af-tree-empty', '项目'));
        projects.forEach(function (p) {
            var pid = parseInt(p.project_id || p.id || 0, 10);
            addItem('p' + pid, '📁 ' + (p.name || ('#' + pid)), 'tree-project');
        });
    };

    /* 范围下拉：全部/组织级 + 各项目（projects 加载后填充，避免重复） */
    FlowApp.prototype.fillMgScope = function () {
        var sel = this.$mgScope;
        if (!sel) return;
        var cur = this._mgScope;
        while (sel.options.length > 2) sel.remove(2);
        (this.projects || []).forEach(function (p) {
            var o = el('option', '', '📁 ' + (p.name || ('#' + p.project_id)));
            o.value = 'p' + p.project_id;
            sel.appendChild(o);
        });
        sel.value = cur;
        if (sel.value !== cur) { sel.value = 'all'; this._mgScope = 'all'; }
    };

    FlowApp.prototype.manageFiltered = function () {
        var self = this;
        var flows = (this.flows || []).slice();
        var scope = this._mgScope;
        if (scope === 'org') {
            flows = flows.filter(function (f) { return (parseInt(f.project_id, 10) || 0) === 0; });
        } else if (scope && scope.charAt(0) === 'p') {
            var pid = parseInt(scope.slice(1), 10) || 0;
            flows = flows.filter(function (f) { return (parseInt(f.project_id, 10) || 0) === pid; });
        }
        // 状态过滤（OPS 模式筛选行三控件之一）
        if (this._mgState) {
            var want = this._mgState;
            flows = flows.filter(function (f) { return (f.status || 'draft') === want; });
        }
        var kw = this._mgSearch;
        if (kw) {
            flows = flows.filter(function (f) {
                var hay = [
                    f.name || '', f.description || '', String(f.flow_id || ''), f.status || '',
                    self.projectName(parseInt(f.project_id, 10) || 0),
                ].join(' ').toLowerCase();
                return hay.indexOf(kw) >= 0;
            });
        }
        // 排序：默认服务端 updated_time DESC；提供名称/节点数/运行次数三种客户端排序
        var sort = this._mgSort || 'updated';
        flows.sort(function (a, b) {
            if (sort === 'name') {
                return String(a.name || '').localeCompare(String(b.name || ''), 'zh');
            }
            if (sort === 'nodes') {
                return (parseInt(b.node_count, 10) || 0) - (parseInt(a.node_count, 10) || 0);
            }
            if (sort === 'runs') {
                var ra = (a.stats && a.stats.run_count) || 0;
                var rb = (b.stats && b.stats.run_count) || 0;
                return rb - ra;
            }
            return (parseInt(b.updated_time, 10) || 0) - (parseInt(a.updated_time, 10) || 0);
        });
        return flows;
    };

    /* 状态动作矩阵（产品经理定稿）：
       draft→启用/禁用  active→暂停/禁用  paused→恢复/禁用  disabled→启用；编排/删除恒在 */
    FlowApp.prototype.mgStatusOps = function (f) {
        var ops = [];
        var st = f.status || 'draft';
        if (st === 'draft') {
            ops.push({ t: '启用', target: 'active', cls: 'op-primary' });
            ops.push({ t: '禁用', target: 'disabled' });
        } else if (st === 'active') {
            ops.push({ t: '暂停', target: 'paused' });
            ops.push({ t: '禁用', target: 'disabled' });
        } else if (st === 'paused') {
            ops.push({ t: '恢复', target: 'active', cls: 'op-primary' });
            ops.push({ t: '禁用', target: 'disabled' });
        } else if (st === 'disabled') {
            ops.push({ t: '启用', target: 'active', cls: 'op-primary' });
        }
        return ops;
    };

    /* OPS 模式行渲染：卡片行（caret+名称+徽标+生命周期+统计chips+手风琴），整行可点展开画布。
       每页 10 条分页——大屏全量行一次性渲染会挤爆滚动区且肉眼无法定位 */
    FlowApp.prototype.renderManage = function () {
        var self = this;
        if (!this.$mgRows) return;
        var allRows = this.manageFiltered();
        this.parkDetail();
        this.$mgRows.innerHTML = '';
        if (this.$mgCount) {
            this.$mgCount.textContent = allRows.length + ' / ' + (this.flows || []).length + ' 个流程';
        }
        if (!allRows.length) {
            var filtered = this._mgSearch || this._mgScope !== 'all' || this._mgState;
            this.$mgRows.appendChild(el('div', 'af-mg-empty',
                filtered ? '无匹配流程——调整筛选或搜索' : '暂无流程——点左侧「新建流程」开始编排'));
            return;
        }
        var mgPageSize = 10;
        var mgPages = Math.max(1, Math.ceil(allRows.length / mgPageSize));
        if (this._mgPage > mgPages) this._mgPage = mgPages;
        if (this._mgPage < 1) this._mgPage = 1;
        var rows = allRows.slice((this._mgPage - 1) * mgPageSize, this._mgPage * mgPageSize);
        var stLabel = { draft: '草稿', active: '启用中', paused: '已暂停', disabled: '已禁用' };
        rows.forEach(function (f) {
            var fid = f.flow_id;
            var st = f.stats || {};
            var row = el('div', 'af-mg-row' + (fid === self.flowId && self.$detail && !self.$detail.hidden ? ' active' : ''));
            row.dataset.flowId = fid;
            // 顶行：caret + 名称 + 描述 + 所属 + 徽标 + 生命周期操作
            var top = el('div', 'af-mg-row-top');
            var caret = el('button', 'af-mg-caret', self._accOpen[fid] ? '▾' : '▸');
            caret.type = 'button';
            caret.title = '展开运行记录';
            caret.dataset.act = 'acc';
            caret.dataset.flowId = fid;
            top.appendChild(caret);
            var nameSpan = el('span', 'af-mg-name', f.name || ('#' + fid));
            // BUG-356：ellipsis 截断元素补 title 悬浮提示——名称/描述在 1024/768
            // 断点必然截断（cw166<sw233 / cw300<sw1172），无 title 则全文永不可达
            nameSpan.title = (f.name || ('#' + fid)) + ' #' + fid;
            nameSpan.appendChild(el('span', 'af-mg-id', '#' + fid));
            top.appendChild(nameSpan);
            if (f.description) {
                var descSpan = el('span', 'af-mg-desc', f.description);
                descSpan.title = f.description;
                top.appendChild(descSpan);
            }
            var pid = parseInt(f.project_id, 10) || 0;
            top.appendChild(el('span', 'af-mg-scope', (pid ? '📁 ' : '🏢 ') + self.projectName(pid)));
            // BUG-325（2026-12-03 R199）：未知 status 不裸渲机器串——合法枚举外的
            // 值（化石写入/越权直插）原样 fallback 会把 enabled/active 这类英文状态码
            // 推上用户视野。未知值一律「—」，原值留 title 供诊断。
            var stRaw = f.status || 'draft';
            var stBadge = el('span', 'af-mg-badge st-' + stRaw, stLabel[stRaw] || '—');
            if (!stLabel[stRaw]) stBadge.title = '未知状态值：' + stRaw;
            top.appendChild(stBadge);
            // 操作收进「⋯」菜单：原 6-8 个按钮平铺每行 ~120px 高，10 条/页列表极长。
            // 保留 ▶运行 为常驻主操作（最高频），其余进下拉
            var ops = el('span', 'af-mg-ops');
            var runBtn = el('button', 'op-primary', '▶ 运行');
            runBtn.type = 'button';
            runBtn.title = '直接启动该流程（使用流程既定配置，不要求先打开画布）';
            runBtn.dataset.act = 'quick-run';
            runBtn.dataset.flowId = fid;
            var rowRunning = parseInt((f.stats || {}).running_count || 0, 10) || 0;
            if (rowRunning > 0) {
                runBtn.disabled = true;
                runBtn.title = '已有 ' + rowRunning + ' 个运行在进行中，禁止重复启动';
            } else if ((f.status || '') === 'disabled' || (f.status || '') === 'paused') {
                runBtn.disabled = true;
                runBtn.title = (f.status === 'paused') ? '流程已暂停，恢复后才能运行' : '流程已禁用，启用后才能运行';
            }
            ops.appendChild(runBtn);
            // ⋯ 菜单：编排/定时/状态迁移/删除
            var menuWrap = el('span', 'af-mg-menu-wrap');
            var menuBtn = el('button', 'af-mg-menu-btn', '⋯');
            menuBtn.type = 'button';
            menuBtn.title = '更多操作';
            menuBtn.dataset.flowId = fid;
            var menu = el('div', 'af-mg-menu');
            menu.hidden = true;
            var addMenuItem = function (label, act, target, cls, title) {
                var mi = el('button', 'af-mg-menu-item' + (cls ? ' ' + cls : ''), label);
                mi.type = 'button';
                mi.dataset.act = act;
                mi.dataset.flowId = fid;
                mi.dataset.flowName = f.name || ('#' + fid);
                if (target) mi.dataset.target = target;
                if (title) mi.title = title;
                mi.addEventListener('click', function (ev) {
                    ev.stopPropagation();
                    menu.hidden = true;
                    // 复用 onManageClick 的 data-act 分发
                    self.onManageClick({ target: mi, stopPropagation: function () {} });
                });
                menu.appendChild(mi);
            };
            addMenuItem('编排', 'edit', '', '', '打开画布编排');
            var sched = f.schedule || null;
            addMenuItem(sched ? ('⏰ 定时：' + (sched.trigger_expr || '定时')) : '⏰ 定时', 'schedule', '', sched && sched.status === 'enabled' ? 'op-sched-on' : '',
                sched ? ('已定时：' + (sched.trigger_expr || '') + '（' + (sched.status === 'enabled' ? '启用中' : '已停用') + '）') : '把该流程转成定时触发');
            self.mgStatusOps(f).forEach(function (op) {
                addMenuItem(op.t, 'status', op.target, op.cls || '', '生命周期：' + op.t);
            });
            // 已停用/已合并的源流程不提供合并拆解入口——节点已并入新流程，
            // 对它操作只会得到「节点太少」的空弹窗迷惑用户（真机体验实证）
            if ((f.status || '') !== 'disabled') {
                addMenuItem('⇄ 合并', 'merge', '', '', '把该流程与其他流程合并为一个（牵头人由你定，重叠角色自动合并）');
                addMenuItem('✂ 拆解', 'split', '', '', '从该流程摘出若干节点独立成子流程');
            }
            addMenuItem('🗑 删除', 'delete', '', 'op-danger', '删除流程');
            menuWrap.appendChild(menuBtn);
            menuWrap.appendChild(menu);
            menuBtn.addEventListener('click', function (ev) {
                ev.stopPropagation();
                // 关其他行的菜单
                document.querySelectorAll('.af-mg-menu').forEach(function (m) { if (m !== menu) m.hidden = true; });
                menu.hidden = !menu.hidden;
            });
            ops.appendChild(menuWrap);
            top.appendChild(ops);
            row.appendChild(top);
            // 元信息行：版本节点数
            row.appendChild(el('div', 'af-mg-meta', 'v' + (f.version || 0) + ' · ' + (f.node_count || 0) + ' 节点'));
            // 统计 chips：运行/tokens/产物/最近运行（运行与产物可点击）
            var chips = el('div', 'af-mg-chips');
            var cRuns = el('span', 'af-mg-chip', '▶ ' + (st.run_count || 0) + ' 次运行');
            cRuns.title = '点击展开运行记录';
            cRuns.dataset.act = 'acc';
            cRuns.dataset.flowId = fid;
            chips.appendChild(cRuns);
            chips.appendChild(el('span', null, 'Σ ' + fmtTokens(st.total_tokens || 0) + ' tok'));
            var delCount = parseInt(st.deliverable_count || 0, 10) || 0;
            var cDel = el('span', 'af-mg-chip', delCount ? ('📦 ' + delCount + ' 产物 · 查看') : '📦 产出无');
            cDel.title = delCount ? '点击查看该流程产物' : '该流程还没有产物';
            cDel.dataset.act = 'deliverables';
            cDel.dataset.flowId = fid;
            chips.appendChild(cDel);
            chips.appendChild(el('span', null, '⏱ ' + (st.last_run_at ? fmtTimeAgo(st.last_run_at) : '未运行')));
            var activeAgents = st.active_agents || [];
            var activeNames = activeAgents.map(function (a) { return a.name || a.node_key || ''; }).filter(Boolean);
            if (st.running_count) {
                var runLabel = '● 运行中 · ' + (st.active_agent_count || 0) + '/' + (f.node_count || 0) + ' 智能体';
                if (activeNames.length) runLabel += '：' + activeNames.join('、');
                var runChip = el('span', 'af-mg-run-chip', runLabel);
                runChip.style.color = 'var(--af-info)';
                chips.appendChild(runChip);
            } else {
                var lastSt = st.last_run_status || '';
                var lastCls = '';
                if (lastSt === 'completed' || lastSt === 'done' || lastSt === 'success') lastCls = 'af-mg-run-chip--ok';
                else if (lastSt === 'failed' || lastSt === 'error') lastCls = 'af-mg-run-chip--err';
                else if (lastSt === 'cancelled') lastCls = 'af-mg-run-chip--muted';
                var lastStText = fmtRunStatus(lastSt);
                var idleChip = el('span', 'af-mg-run-chip ' + lastCls,
                    lastSt ? ('○ 上次：' + lastStText) : '○ 空闲 · 无智能体在跑');
                chips.appendChild(idleChip);
            }
            row.appendChild(chips);
            var delLine = el('div', 'af-mg-dels');
            // 「产出：」展示的是「最近一个批次(run)」的产物——后端 recent_deliverables 已限定该批，
            // 「更多」也以本批产物数(latest_deliverable_count)为准，避免把历史批次的产物混进来误导判断。
            var latestCount = parseInt(st.latest_deliverable_count, 10) || 0;
            var latestRunId = parseInt(st.latest_run_id, 10) || 0;
            if (latestRunId > 0) {
                delLine.appendChild(el('span', 'af-mg-dels-batch', '本批 run#' + latestRunId + '：'));
            }
            var recent = st.recent_deliverables || [];
            if (!recent.length) {
                // BUG-325（2026-12-03 R199）：「产出：产出无」双重否定复读——
                // 无 run 时标签与空态文案各自独立表达「无」，并列即复读。
                // 有 run 无产物：批次标签已交代语境，空态直说「无产物」；
                // 无 run：单一完整句「尚无产出」。
                delLine.appendChild(el('span', 'af-mg-del empty', latestRunId > 0 ? '无产物' : '尚无产出'));
            } else {
                recent.forEach(function (d) {
                    var kind = (d.type || 'file').toLowerCase();
                    var icon = kind.indexOf('video') >= 0 ? '🎬' : (kind.indexOf('image') >= 0 ? '🖼' : '📄');
                    var b = el('span', 'af-mg-del', icon + ' ' + (d.name || ('#' + d.deliverable_id)));
                    b.title = '点击直接查看产物';
                    b.dataset.act = 'deliverable-one';
                    b.dataset.flowId = fid;
                    b.dataset.deliverableId = d.deliverable_id;
                    delLine.appendChild(b);
                });
                if (latestCount > recent.length) {
                    var more = el('span', 'af-mg-del', '＋' + (latestCount - recent.length) + ' 更多');
                    more.dataset.act = 'deliverables';
                    more.dataset.flowId = fid;
                    delLine.appendChild(more);
                }
            }
            row.appendChild(delLine);
            // 手风琴容器：运行记录异步填充
            var acc = el('div', 'af-mg-acc');
            acc.dataset.flowId = fid;
            acc.hidden = !self._accOpen[fid];
            if (self._accOpen[fid]) self.fillAccRuns(fid, acc);
            row.appendChild(acc);
            self.$mgRows.appendChild(row);
        });
        // 分页条（‹ 1 2 3 … ›）：仅 >pageSize 条时出现
        this.$mgRows.appendChild(this.renderPager({
            total: allRows.length,
            page: this._mgPage,
            pageSize: mgPageSize,
            onPage: function (p) { self._mgPage = p; self.renderManage(); },
        }));
        this.mountDetailInline();
        this._bindMgMenuDismiss();
    };

    /* ============ R274：流程合并弹窗（手动入口，与聊天智能体同一后端执行器） ============
       流程：选流程(≥2) → analyze_only 预分析 → 牵头人点选（重叠角色自动合并仅提示）
       → 带 5 分钟倒计时（超时未确认自动按最优解执行，与聊天入口口径一致）→ postMerge 执行 */
    FlowApp.prototype.openMergeDialog = function (fid, fname) {
        var self = this;
        fid = parseInt(fid, 10) || 0;
        if (!fid) return;
        var pid = 0;
        (this.flows || []).forEach(function (x) { if (parseInt(x.flow_id, 10) === fid) pid = parseInt(x.project_id, 10) || 0; });
        // 候选流程=同项目、未禁用、非自身
        var candidates = (this.flows || []).filter(function (x) {
            return parseInt(x.flow_id, 10) !== fid
                && (parseInt(x.project_id, 10) || 0) === pid
                && (x.status || '') !== 'disabled';
        });
        if (!candidates.length) {
            notify('该项目下没有其他可合并的流程（已合并/已停用的流程不参与）');
            return;
        }

        var old = document.getElementById('afMergeModal');
        if (old) old.remove();
        var mask = el('div', 'af-modal-mask');
        mask.id = 'afMergeModal';
        var box = el('div', 'af-modal');
        box.style.maxWidth = '560px';
        var head = el('div', 'af-modal-head');
        head.appendChild(el('span', 'af-modal-title', '⇄ 合并流程 · ' + esc(fname || ('#' + fid))));
        var x = el('button', 'af-modal-x', '×');
        x.type = 'button';
        head.appendChild(x);
        box.appendChild(head);
        var body = el('div', 'af-modal-body');

        body.appendChild(el('div', 'af-sched-hint',
            '勾选要和「' + (fname || ('#' + fid)) + '」合并的流程（按勾选顺序首尾串联）。'
            + '重叠角色会自动合并为单一节点；源流程合并后停用、其定时任务一并拆除（合并流程不继承定时）。'));

        /* 第一步：勾选流程 */
        var pickWrap = el('div', 'af-merge-picks');
        var picked = [];
        candidates.forEach(function (x) {
            var cid = parseInt(x.flow_id, 10);
            var row = el('label', 'af-merge-pick');
            row.style.cssText = 'display:flex;align-items:center;gap:8px;padding:6px 4px;cursor:pointer;';
            var chk = document.createElement('input');
            chk.type = 'checkbox';
            chk.addEventListener('change', function () {
                if (chk.checked) picked.push(cid);
                else { var i = picked.indexOf(cid); if (i >= 0) picked.splice(i, 1); }
                nextBtn.disabled = picked.length < 1;
            });
            row.appendChild(chk);
            row.appendChild(el('span', null, esc(x.name || ('#' + cid)) + ' #' + cid + '（' + (x.node_count || 0) + ' 节点）'));
            pickWrap.appendChild(row);
        });
        body.appendChild(pickWrap);

        /* 第二步容器（预分析后填充） */
        var step2 = el('div', 'af-merge-step2');
        body.appendChild(step2);
        box.appendChild(body);

        var foot = el('div', 'af-modal-foot');
        var cancel = el('button', null, '取消');
        cancel.type = 'button';
        var nextBtn = el('button', 'af-btn-danger', '下一步：分析重叠与牵头人');
        nextBtn.type = 'button';
        nextBtn.disabled = true;
        nextBtn.style.background = 'var(--af-info, #4a9eff)';
        foot.appendChild(cancel);
        foot.appendChild(nextBtn);
        box.appendChild(foot);
        mask.appendChild(box);
        document.body.appendChild(mask);
        var close = function () { mask.remove(); };
        x.addEventListener('click', close);
        cancel.addEventListener('click', close);
        mask.addEventListener('click', function (e) { if (e.target === mask) close(); });

        var countdownTimer = 0;
        nextBtn.addEventListener('click', function () {
            // 真机体验实证 bug：进入第二步后此监听器不退出的话，点「确认合并」会
            // 连带重跑第一步逻辑（重发 analyze 请求、step2 重渲染），onclick 读取的
            // 输入控件被重置。phase 标记一次性隔断。
            if (nextBtn.dataset.phase === 'confirm') return;
            var ids = [fid].concat(picked);
            nextBtn.disabled = true;
            nextBtn.textContent = '分析中…';
            apiPost(API + '/merge', { flow_ids: ids, analyze_only: 1 }).then(function (res) {
                if (!res || !res.success) {
                    notify((res && res.msg) || '合并预分析失败');
                    nextBtn.disabled = false;
                    nextBtn.textContent = '下一步：分析重叠与牵头人';
                    return;
                }
                var data = res.data || {};
                step2.innerHTML = '';
                /* 重叠提示（仅提示，无需决策） */
                if ((data.overlap_roles || []).length) {
                    var names = data.overlap_roles.map(function (r) { return r.name; }).join('、');
                    var ov = el('div', 'af-merge-overlap', '⚠ 检测到角色重叠：' + names + ' 在多个流程中都出现——合并后将自动合并为单一节点（无需你处理）。');
                    ov.style.cssText = 'margin:10px 0;padding:8px;border-radius:6px;background:rgba(230,180,60,.12);font-size:12.5px;';
                    step2.appendChild(ov);
                }
                /* 牵头人点选 + 5 分钟倒计时 */
                var leadTitle = el('div', null, '');
                leadTitle.style.cssText = 'margin:12px 0 6px;font-weight:600;font-size:13px;';
                step2.appendChild(leadTitle);
                var cdSpan = el('span', 'af-merge-cd', '');
                cdSpan.style.cssText = 'font-weight:400;color:var(--af-muted,#999);font-size:12px;margin-left:8px;';
                var leadLabel = document.createTextNode('合并后由哪个角色牵头领导？');
                leadTitle.appendChild(leadLabel);
                leadTitle.appendChild(cdSpan);
                var leadPick = el('div', 'af-merge-leads');
                var chosenLead = parseInt(data.optimal_lead_role_id, 10) || 0;
                (data.candidates || []).forEach(function (c) {
                    var opt = el('button', 'af-merge-lead' + (parseInt(c.role_id, 10) === chosenLead ? ' picked' : ''),
                        (c.recommended ? '★ ' : '') + esc(c.name) + ' #' + c.role_id);
                    opt.type = 'button';
                    opt.title = c.reason || '';
                    opt.style.cssText = 'display:block;width:100%;text-align:left;margin:4px 0;padding:7px 10px;border-radius:6px;border:1px solid var(--af-border,#444);background:transparent;color:inherit;cursor:pointer;font-size:13px;'
                        + (parseInt(c.role_id, 10) === chosenLead ? 'border-color:var(--af-info,#4a9eff);background:rgba(74,158,255,.12);' : '');
                    opt.addEventListener('click', function () {
                        chosenLead = parseInt(c.role_id, 10);
                        leadPick.querySelectorAll('.af-merge-lead').forEach(function (b) {
                            b.style.borderColor = 'var(--af-border,#444)';
                            b.style.background = 'transparent';
                        });
                        opt.style.borderColor = 'var(--af-info,#4a9eff)';
                        opt.style.background = 'rgba(74,158,255,.12)';
                    });
                    leadPick.appendChild(opt);
                });
                step2.appendChild(leadPick);

                /* 5 分钟倒计时：超时自动按最优解执行（与聊天入口同一口径） */
                var remain = parseInt(data.timeout_seconds, 10) || 300;
                var autoFired = false;
                var tick = function () {
                    if (autoFired) return;
                    if (remain <= 0) {
                        autoFired = true;
                        clearInterval(countdownTimer);
                        cdSpan.textContent = '（已超时，按最优解自动执行…）';
                        doMerge(parseInt(data.optimal_lead_role_id, 10) || 0, true);
                        return;
                    }
                    var mm = Math.floor(remain / 60), ss = remain % 60;
                    cdSpan.textContent = '（' + mm + ':' + (ss < 10 ? '0' : '') + ss + ' 后未确认将按最优解自动执行）';
                    remain--;
                };
                tick();
                countdownTimer = setInterval(tick, 1000);

                nextBtn.textContent = '确认合并';
                nextBtn.disabled = false;
                nextBtn.dataset.phase = 'confirm';
                nextBtn.onclick = function () {
                    if (autoFired) return;
                    autoFired = true;
                    clearInterval(countdownTimer);
                    doMerge(chosenLead, false);
                };
            }).catch(function () {
                notify('合并预分析请求失败');
                nextBtn.disabled = false;
                nextBtn.textContent = '下一步：分析重叠与牵头人';
            });
        });

        function doMerge(leadRoleId, isAuto) {
            nextBtn.disabled = true;
            nextBtn.textContent = '合并执行中…';
            apiPost(API + '/merge', { flow_ids: [fid].concat(picked), lead_role_id: leadRoleId }).then(function (res) {
                if (!res || !res.success) {
                    notify('合并失败：' + ((res && res.msg) || '未知错误'));
                    nextBtn.disabled = false;
                    nextBtn.textContent = '确认合并';
                    autoFired = false;
                    return;
                }
                var d = res.data || {};
                notify((isAuto ? '超时已按最优解' : '') + '合并完成：新流程 #' + (d.flow_id || 0) + '「' + (d.name || '') + '」'
                    + ((d.disabled_schedules || []).length ? '，已拆除源流程定时 ' + d.disabled_schedules.length + ' 个' : ''), 'success');
                close();
                apiGet(API + '/flows').then(function (rr) {
                    if (rr && rr.success) self.flows = (rr.data && rr.data.flows) || self.flows;
                    self.renderManage();
                });
            }).catch(function () {
                notify('合并请求失败');
                nextBtn.disabled = false;
                nextBtn.textContent = '确认合并';
                autoFired = false;
            });
        }
    };

    /* ============ R274：流程拆解弹窗 ============
       勾选节点摘出独立 → 牵头人点选（候选=摘出链角色）+ 是否定时 → 5 分钟倒计时 → postSplit */
    FlowApp.prototype.openSplitDialog = function (fid, fname) {
        var self = this;
        fid = parseInt(fid, 10) || 0;
        if (!fid) return;
        apiPost(API + '/split', { flow_id: fid, analyze_only: 1 }).then(function (res) {
            if (!res || !res.success) {
                notify((res && res.msg) || '拆解预分析失败');
                return;
            }
            var data = res.data || {};
            var nodes = data.nodes || [];
            if (nodes.length < 2) {
                notify('该流程节点太少，没有可拆解的子链');
                return;
            }
            var old = document.getElementById('afSplitModal');
            if (old) old.remove();
            var mask = el('div', 'af-modal-mask');
            mask.id = 'afSplitModal';
            var box = el('div', 'af-modal');
            box.style.maxWidth = '560px';
            var head = el('div', 'af-modal-head');
            head.appendChild(el('span', 'af-modal-title', '✂ 拆解流程 · ' + esc(fname || ('#' + fid))));
            var x = el('button', 'af-modal-x', '×');
            x.type = 'button';
            head.appendChild(x);
            box.appendChild(head);
            var body = el('div', 'af-modal-body');
            body.appendChild(el('div', 'af-sched-hint',
                '勾选要摘出独立的节点（保持原顺序串联成子流程）。源流程摘除这些节点后自动重连剩余链——不能摘走全部节点。'));

            var pickWrap = el('div', 'af-split-picks');
            var picked = [];
            nodes.forEach(function (n) {
                var row = el('label', 'af-split-pick');
                row.style.cssText = 'display:flex;align-items:center;gap:8px;padding:6px 4px;cursor:pointer;';
                var chk = document.createElement('input');
                chk.type = 'checkbox';
                chk.dataset.nodeKey = n.node_key;
                chk.addEventListener('change', function () {
                    if (chk.checked) {
                        /* 保持原顺序 */
                        picked = nodes.filter(function (nn) {
                            var el2 = pickWrap.querySelector('input[data-node-key="' + nn.node_key + '"]');
                            return el2 && el2.checked;
                        }).map(function (nn) { return nn.node_key; });
                    } else {
                        var i = picked.indexOf(n.node_key);
                        if (i >= 0) picked.splice(i, 1);
                    }
                    var allChecked = pickWrap.querySelectorAll('input:checked').length === nodes.length;
                    nextBtn.disabled = picked.length < 1 || allChecked;
                    if (allChecked) notify('不能摘走全部节点——那等于整个流程独立');
                });
                row.appendChild(chk);
                row.appendChild(el('span', null, esc(n.label || n.node_key) + '（' + n.node_key + '）'));
                pickWrap.appendChild(row);
            });
            body.appendChild(pickWrap);

            var step2 = el('div', 'af-split-step2');
            body.appendChild(step2);
            box.appendChild(body);

            var foot = el('div', 'af-modal-foot');
            var cancel = el('button', null, '取消');
            cancel.type = 'button';
            var nextBtn = el('button', 'af-btn-danger', '下一步：牵头人与定时');
            nextBtn.type = 'button';
            nextBtn.disabled = true;
            nextBtn.style.background = 'var(--af-info, #4a9eff)';
            foot.appendChild(cancel);
            foot.appendChild(nextBtn);
            box.appendChild(foot);
            mask.appendChild(box);
            document.body.appendChild(mask);
            var close = function () { mask.remove(); };
            x.addEventListener('click', close);
            cancel.addEventListener('click', close);
            mask.addEventListener('click', function (e) { if (e.target === mask) close(); });

            var countdownTimer = 0;
            nextBtn.addEventListener('click', function () {
                // 真机体验实证 bug：与合并弹窗同源——进入第二步后此监听器必须退出，
                // 否则点「确认拆解」连带重跑第一步：step2 重渲染、cronInput 引用被
                // 重置为新的空元素，onclick 永远读到空 cron 且合法 cron 无法校验。
                if (nextBtn.dataset.phase === 'confirm') return;
                step2.innerHTML = '';
                /* 牵头人候选=摘出链角色 */
                var roleIds = [];
                nodes.forEach(function (n) {
                    if (picked.indexOf(n.node_key) >= 0 && (parseInt(n.role_id, 10) || 0) > 0 && roleIds.indexOf(parseInt(n.role_id, 10)) < 0) {
                        roleIds.push(parseInt(n.role_id, 10));
                    }
                });
                var chosenLead = roleIds[0] || 0;
                var leadTitle = el('div', null, '');
                leadTitle.style.cssText = 'margin:12px 0 6px;font-weight:600;font-size:13px;';
                var cdSpan = el('span', 'af-split-cd', '');
                cdSpan.style.cssText = 'font-weight:400;color:var(--af-muted,#999);font-size:12px;margin-left:8px;';
                leadTitle.appendChild(document.createTextNode('子流程由哪个角色牵头？'));
                leadTitle.appendChild(cdSpan);
                step2.appendChild(leadTitle);
                var leadPick = el('div', 'af-split-leads');
                roleIds.forEach(function (rid, idx) {
                    var roleName = '#' + rid;
                    (self.roles || []).forEach(function (r) { if (parseInt(r.role_id, 10) === rid) roleName = (r.name || roleName) + ' #' + rid; });
                    var opt = el('button', 'af-split-lead', (idx === 0 ? '★ ' : '') + esc(roleName));
                    opt.type = 'button';
                    opt.style.cssText = 'display:block;width:100%;text-align:left;margin:4px 0;padding:7px 10px;border-radius:6px;border:1px solid var(--af-border,#444);background:transparent;color:inherit;cursor:pointer;font-size:13px;'
                        + (rid === chosenLead ? 'border-color:var(--af-info,#4a9eff);background:rgba(74,158,255,.12);' : '');
                    opt.addEventListener('click', function () {
                        chosenLead = rid;
                        leadPick.querySelectorAll('.af-split-lead').forEach(function (b) {
                            b.style.borderColor = 'var(--af-border,#444)';
                            b.style.background = 'transparent';
                        });
                        opt.style.borderColor = 'var(--af-info,#4a9eff)';
                        opt.style.background = 'rgba(74,158,255,.12)';
                    });
                    leadPick.appendChild(opt);
                });
                step2.appendChild(leadPick);

                /* 定时选择 */
                var schedWrap = el('div', 'af-split-sched');
                schedWrap.style.cssText = 'margin-top:12px;';
                schedWrap.appendChild(el('div', null, '子流程要定时自动跑吗？（留空=不定时，手动触发）'));
                var cronInput = document.createElement('input');
                cronInput.type = 'text';
                cronInput.placeholder = 'cron 表达式，如 0 9 * * *（每天9点）';
                cronInput.style.cssText = 'width:100%;margin-top:6px;padding:7px 10px;border-radius:6px;border:1px solid var(--af-border,#444);background:transparent;color:inherit;font-size:13px;';
                schedWrap.appendChild(cronInput);
                step2.appendChild(schedWrap);

                /* 倒计时：超时自动执行（首角色牵头、不设定时） */
                var remain = parseInt(data.timeout_seconds, 10) || 300;
                var autoFired = false;
                var tick = function () {
                    if (autoFired) return;
                    if (remain <= 0) {
                        autoFired = true;
                        clearInterval(countdownTimer);
                        cdSpan.textContent = '（已超时，按最优解自动执行…）';
                        doSplit(chosenLead, '', true);
                        return;
                    }
                    var mm = Math.floor(remain / 60), ss = remain % 60;
                    cdSpan.textContent = '（' + mm + ':' + (ss < 10 ? '0' : '') + ss + ' 后未确认将按最优解自动执行）';
                    remain--;
                };
                tick();
                countdownTimer = setInterval(tick, 1000);

                nextBtn.textContent = '确认拆解';
                nextBtn.dataset.phase = 'confirm';
                nextBtn.onclick = function () {
                    if (autoFired) return;
                    /* cron 前端预校验（真机体验补）：非法表达式走到服务端才失败时
                       子流程已创建成孤儿——拦在本地给即时反馈 */
                    var cronVal = String(cronInput.value || '').trim();
                    if (cronVal !== '') {
                        var parts = cronVal.split(/\s+/);
                        var fieldOk = function (p) { return /^(\*|\*\/\d+|\d+(-\d+)?(\/\d+)?)(,(\*|\*\/\d+|\d+(-\d+)?(\/\d+)?))*$/.test(p); };
                        if (parts.length !== 5 || !parts.every(fieldOk)) {
                            notify('cron 表达式格式不对——应为 5 段（分 时 日 月 周），如 "30 8 * * *"；不留空则校验通过才能拆解');
                            cronInput.focus();
                            return;
                        }
                    }
                    autoFired = true;
                    clearInterval(countdownTimer);
                    doSplit(chosenLead, cronVal, false);
                };
            });

            function doSplit(leadRoleId, cron, isAuto) {
                nextBtn.disabled = true;
                nextBtn.textContent = '拆解执行中…';
                apiPost(API + '/split', {
                    flow_id: fid,
                    node_keys: picked,
                    lead_role_id: leadRoleId,
                    schedule_cron: cron,
                }).then(function (res) {
                    if (!res || !res.success) {
                        notify('拆解失败：' + ((res && res.msg) || '未知错误'));
                        nextBtn.disabled = false;
                        nextBtn.textContent = '确认拆解';
                        autoFired = false;
                        return;
                    }
                    var d = res.data || {};
                    notify((isAuto ? '超时已按最优解' : '') + '拆解完成：子流程 #' + (d.flow_id || 0) + '「' + (d.name || '') + '」已独立'
                        + ((d.schedule && d.schedule.cron) ? '，定时 ' + d.schedule.cron : ''), 'success');
                    close();
                    apiGet(API + '/flows').then(function (rr) {
                        if (rr && rr.success) self.flows = (rr.data && rr.data.flows) || self.flows;
                        self.renderManage();
                    });
                }).catch(function () {
                    notify('拆解请求失败');
                    nextBtn.disabled = false;
                    nextBtn.textContent = '确认拆解';
                    autoFired = false;
                });
            }
        }).catch(function () {
            notify('拆解预分析请求失败');
        });
    };

    FlowApp.prototype.onManageClick = function (e) {
        // 手风琴区内点击（运行记录的操作按钮）不触发行展开
        if (e.target.closest('.af-mg-acc')) return;
        // ⋯ 菜单按钮本身：切换菜单显隐，不触发行展开
        var menuBtn = e.target.closest('.af-mg-menu-btn');
        if (menuBtn) {
            e.stopPropagation();
            var wrap = menuBtn.parentNode;
            var menu = wrap && wrap.querySelector('.af-mg-menu');
            if (menu) {
                document.querySelectorAll('.af-mg-menu').forEach(function (m) { if (m !== menu) m.hidden = true; });
                menu.hidden = !menu.hidden;
            }
            return;
        }
        // 菜单项点击：走 data-act 分发后关闭菜单
        var menuItem = e.target.closest('.af-mg-menu-item');
        if (menuItem) {
            e.stopPropagation();
            var mid = menuItem.closest('.af-mg-menu');
            if (mid) mid.hidden = true;
        }
        var btn = e.target.closest('[data-act]');
        if (btn) {
            e.stopPropagation();
            var bfid = parseInt(btn.dataset.flowId, 10) || 0;
            if (!bfid) return;
            var act = btn.dataset.act;
            if (act === 'edit') {
                this.guardSwitch(function () { this.openFlow(bfid); });
            } else if (act === 'quick-run') {
                this.quickRunFlow(bfid, btn);
            } else if (act === 'delete') {
                this.askFlowDeleteAssets(bfid, btn.dataset.flowName || '');
            } else if (act === 'status') {
                this.setFlowStatus(bfid, btn.dataset.target, btn);
            } else if (act === 'acc') {
                this.toggleFlowAcc(bfid);
            } else if (act === 'deliverables') {
                this.openDeliverablesFor(bfid);
            } else if (act === 'deliverable-one') {
                this.openDeliverablesFor(bfid, parseInt(btn.dataset.deliverableId, 10) || 0);
            } else if (act === 'schedule') {
                this.openScheduleDialog(bfid, btn.dataset.flowName || '');
            } else if (act === 'merge') {
                this.openMergeDialog(bfid, btn.dataset.flowName || '');
            } else if (act === 'split') {
                this.openSplitDialog(bfid, btn.dataset.flowName || '');
            }
            return;
        }
        // 整行点击 = 展开画布详情；再点同一行 = 收起（toggle）
        var row = e.target.closest('.af-mg-row');
        if (!row) return;
        var fid = parseInt(row.dataset.flowId, 10) || 0;
        if (!fid) return;
        var detailOpen = this.$detail && !this.$detail.hidden;
        if (detailOpen && this.flowId === fid) {
            this.hideDetail();
            return;
        }
        this.guardSwitch(function () { this.openFlow(fid); });
    };

    /* 点击页面其他区域关闭所有 ⋯ 菜单 */
    FlowApp.prototype._bindMgMenuDismiss = function () {
        var self = this;
        if (this._mgMenuDismissBound) return;
        this._mgMenuDismissBound = true;
        document.addEventListener('click', function (e) {
            if (e.target.closest('.af-mg-menu-wrap')) return;
            document.querySelectorAll('.af-mg-menu').forEach(function (m) { m.hidden = true; });
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                document.querySelectorAll('.af-mg-menu').forEach(function (m) { m.hidden = true; });
            }
        });
    };


    /* 列表直启：先预检——缺参流程不空跑，打开画布交给运行面板内联表单收集；
       无输入需求/信息就绪才静默直启 */
    FlowApp.prototype.quickRunFlow = function (fid, btn) {
        var self = this;
        fid = parseInt(fid, 10) || 0;
        if (!fid || (btn && btn.disabled)) return;
        var flow = null;
        (this.flows || []).forEach(function (x) { if (parseInt(x.flow_id, 10) === fid) flow = x; });
        if (flow && flow.stats && (parseInt(flow.stats.running_count || 0, 10) || 0) > 0) {
            notify('该流程已有运行在进行中，禁止重复启动');
            return;
        }
        // 模板实例未补全变量禁止直启（与 runFlow 前置闸同口径）：列表快捷运行
        // 不打开画布，直接引导到画布拉起变量补全向导
        if (parseInt(flow && flow.has_unresolved_vars, 10) === 1) {
            notify('该流程存在未解析变量，请先补全变量再运行');
            self.guardSwitch(function () {
                this.openFlow(fid);
                // openFlow 异步：等画布落地后再拉起向导（最多 5s）
                var tries = 0;
                var waitOpen = function () {
                    tries++;
                    if (self.flowId === fid) {
                        self.showVariableWizard(fid, self._unresolvedVars || []);
                        return;
                    }
                    if (tries < 25) setTimeout(waitOpen, 200);
                };
                setTimeout(waitOpen, 200);
            });
            return;
        }
        if (btn) { btn.disabled = true; btn.textContent = '预检中…'; }
        var restoreBtn = function (label) {
            if (btn) { btn.disabled = false; btn.textContent = label || '▶ 运行'; }
        };
        apiPost(API + '/run-preflight', { flow_id: fid, input_text: '' }).then(function (res) {
            if (!res || !res.success || !res.data) {
                notify((res && res.msg) || '启动预检失败');
                restoreBtn();
                return;
            }
            var pf = res.data;
            if (pf.verdict === 'blocked') {
                notify(pf.question || '流程当前不可启动');
                restoreBtn();
                return;
            }
            if (pf.verdict === 'ask') {
                // 缺参：打开画布（展开该流程详情），由运行面板内联表单接手收集
                restoreBtn('▶ 运行');
                notify('该流程启动前需要填写信息，请在运行面板中补充');
                self.guardSwitch(function () {
                    this.openFlow(fid);
                    // openFlow 异步：轮询等画布落地后再挂表单（最多 5s），避免固定延迟竞态
                    var tries = 0;
                    var waitOpen = function () {
                        tries++;
                        if (self.flowId === fid) {
                            self.showRunAskForm(pf, '');
                            return;
                        }
                        if (tries < 25) setTimeout(waitOpen, 200);
                    };
                    setTimeout(waitOpen, 200);
                });
                return;
            }
            // ready：静默直启（BUG-79：服务端 system 起跑，关页/切页运行不死）
            if (btn) { btn.disabled = true; btn.textContent = '启动中…'; }
            apiPost(API + '/run', {
                flow_id: fid,
                input_text: pf.effective_input || '按流程既定目标执行',
                request_id: 'flow_quick_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 10),
                // 执行模式随启动请求下发（2026-12-11）：页面徽标必须真正决定节点执行位置
                exec_mode: self.execMode === 'server' ? 'server' : 'detached',
            }).then(function (res) {
                if (!res || !res.success) {
                    notify('流程启动失败：' + ((res && res.msg) || '服务无响应'));
                    restoreBtn();
                    return;
                }
                // BUG-33：「已启动」写入旧 btn 是死操作——refreshFlowsUntilSettled 重渲染
                // 整表后该 DOM 已脱离文档，用户永远看不到；且重渲染后 running_count>0
                // 按钮又变禁用态。成功反馈走 toast 而非按钮文本（DOM 生命周期免疫）。
                notify('流程已启动，运行过程可在流程行「运行」chip 或画布运行面板查看', 'success');
                setTimeout(function () { self.refreshFlowsUntilSettled(fid, 0); }, 1200);
            }).catch(function (e) {
                notify('流程启动失败：' + ((e && e.message) || e || '未知错误'));
                restoreBtn();
            });
        }).catch(function () {
            notify('启动预检请求失败');
            restoreBtn();
        });
    };


    /* 直启后统计沉降：运行中每 2s 再刷，避免短跑/中长跑完成后残留“运行中”旧态 */
    FlowApp.prototype.refreshFlowsUntilSettled = function (fid, attempt) {
        var self = this;
        attempt = parseInt(attempt, 10) || 0;
        apiGet(API + '/flows').then(function (res) {
            if (res && res.success) self.flows = (res.data && res.data.flows) || self.flows;
            self.renderProjectTree();
            self.renderManage();
            var target = null;
            (self.flows || []).forEach(function (f) { if (parseInt(f.flow_id, 10) === fid) target = f; });
            var running = target && target.stats ? (parseInt(target.stats.running_count || 0, 10) || 0) : 0;
            if (running > 0 && attempt < 20) {
                setTimeout(function () { self.refreshFlowsUntilSettled(fid, attempt + 1); }, 2000);
            }
        }).catch(function () {
            if (attempt < 3) setTimeout(function () { self.refreshFlowsUntilSettled(fid, attempt + 1); }, 2000);
        });
    };

    /* 生命周期迁移：乐观禁用按钮防连点，成功后本地同步两处列表（不整页重拉） */
    FlowApp.prototype.setFlowStatus = function (fid, target, btn) {
        var self = this;
        if (btn) btn.disabled = true;
        apiPost(API + '/status', { flow_id: fid, status: target }).then(function (res) {
            if (!res || !res.success) {
                notify((res && res.msg) || '状态变更失败');
                if (btn) btn.disabled = false;
                return;
            }
            // BUG-34：成功必须有人话回执——服务端 msg（已启用/已暂停/已禁用）此前被静默吞掉，
            // 菜单关闭+行重渲染后用户零确认；显式 success 类型（「已禁用」命中警示态排除正则，不靠自动判型）
            notify('' + (res.msg || '状态已变更'), 'success');
            (self.flows || []).forEach(function (f) {
                if (parseInt(f.flow_id, 10) === fid) f.status = target;
            });
            // 若恰是当前画布打开的流程，顶栏状态同步
            if (fid === self.flowId && self.$status) {
                self.$status.value = target;
                self.renderStatusChip();
            }
            self.renderManage();
        }).catch(function () {
            notify('状态变更失败：网络错误');
            if (btn) btn.disabled = false;
        });
    };

    /* 切换流程前先冲刷自动保存：防抖窗口内（800ms）的编辑不得丢失 */
    FlowApp.prototype.guardSwitch = function (fn) {
        var self = this;
        this.flushAutoSave().then(function () { fn.call(self); });
    };

    /* ---------- 流程行手风琴：异步加载该流程运行记录 ---------- */

    FlowApp.prototype.toggleFlowAcc = function (fid) {
        if (!fid) return;
        this._accOpen[fid] = !this._accOpen[fid];
        this.renderManage();
        if (this._accOpen[fid]) {
            var row = this.$mgRows.querySelector('.af-mg-row[data-flow-id="' + fid + '"]');
            if (row && row.scrollIntoView) row.scrollIntoView({ block: 'nearest' });
        }
    };

    FlowApp.prototype.fillAccRuns = function (fid, accEl) {
        var self = this;
        if (!accEl) return;
        accEl.innerHTML = '';
        accEl.appendChild(el('div', 'af-acc-loading', '加载运行记录…'));
        apiGet(API + '/runs?flow_id=' + fid).then(function (res) {
            if (!accEl.isConnected || !self._accOpen[fid]) return;
            accEl.innerHTML = '';
            var runs = (res && res.data && res.data.runs) || [];
            if (!runs.length) {
                accEl.appendChild(el('div', 'af-acc-empty', '暂无运行记录'));
                return;
            }
            // 手风琴运行记录分页：每页 5 条
            var accPageSize = 5;
            var accPages = Math.max(1, Math.ceil(runs.length / accPageSize));
            var accPage = Math.max(1, Math.min(accPages, self._accPage[fid] || 1));
            self._accPage[fid] = accPage;
            var hasLive = false;
            runs.slice((accPage - 1) * accPageSize, accPage * accPageSize).forEach(function (r) {
                if (['queued', 'running', 'awaiting_approval'].indexOf(r.status) >= 0) hasLive = true;
                accEl.appendChild(self.runRow(r));
            });
            // 有进行中 run 时第一页才有意义（live 恒在首页）；仍检查全部便于自动刷新
            if (!hasLive) {
                for (var li = 0; li < runs.length; li++) {
                    if (['queued', 'running', 'awaiting_approval'].indexOf(runs[li].status) >= 0) { hasLive = true; break; }
                }
            }
            accEl.appendChild(self.renderPager({
                total: runs.length,
                page: accPage,
                pageSize: accPageSize,
                onPage: function (p) {
                    self._accPage[fid] = p;
                    var acc = self.$mgRows && self.$mgRows.querySelector('.af-mg-acc[data-flow-id="' + fid + '"]');
                    if (acc) self.fillAccRuns(fid, acc);
                },
            }));
            if (hasLive) self.refreshAccSoon(fid);
        });
    };

    /* 有进行中 run 的手风琴 6s 后自动刷新一次（收起即停） */
    FlowApp.prototype.refreshAccSoon = function (fid) {
        var self = this;
        setTimeout(function () {
            if (!self._accOpen[fid]) return;
            var acc = self.$mgRows.querySelector('.af-mg-acc[data-flow-id="' + fid + '"]');
            if (acc) self.fillAccRuns(fid, acc);
        }, 6000);
    };

    FlowApp.prototype.accOpBtn = function (text, cls, fn) {
        var b = el('button', 'af-rr-btn' + (cls ? ' ' + cls : ''), text);
        b.type = 'button';
        b.addEventListener('click', function (e) {
            e.stopPropagation();
            fn();
        });
        return b;
    };

    FlowApp.prototype.runRow = function (r) {
        var self = this;
        var row = el('div', 'af-runrow');
        var top = el('div', 'af-runrow-top');
        top.appendChild(el('span', 'st-' + esc(r.status), '●'));
        top.appendChild(el('span', null, '#' + r.run_id + ' ' + esc(fmtRunStatus(r.status))));
        top.appendChild(el('span', 'af-runrow-time', fmtTimeAgo(r.created_time)));
        row.appendChild(top);
        var metaParts = [];
        if (r.tokens) metaParts.push(fmtTokens(r.tokens) + ' tokens');
        if (r.deliverable_count) metaParts.push(r.deliverable_count + ' 产物');
        var dur = fmtRunDur(r);
        if (dur) metaParts.push('耗时 ' + dur);
        if (metaParts.length) row.appendChild(el('div', 'af-runrow-meta', metaParts.join(' · ')));
        if (r.input_text) row.appendChild(el('div', 'af-runrow-input', r.input_text));
        var ops = el('div', 'af-runrow-ops');
        ops.appendChild(this.accOpBtn('详情', '', function () { self.showRunDetail(r.run_id); }));
        ops.appendChild(this.accOpBtn('打开编排', 'primary', function () { self.openRunCanvas(r); }));
        // BUG-84：失败/取消的 run 此前没有任何重跑入口——用户只能从头 ▶运行
        // 整个流程（还得自己记得填输入）。重跑继承原输入走标准预检链：
        // 缺参收集/并发门禁/确认语义与手动运行完全同构。
        // 手风琴行可能属于非当前打开的流程——跨流程重跑先切画布再接力预检
        // （_pendingRerun 在 openFlow 加载完成的尾部消费）。
        if (r.status === 'failed' || r.status === 'cancelled' || r.status === 'expired') {
            // 2026-12-05 流程韧性：续跑入口（仅 failed）——resume-in-place 保留 done 节点
            // 成果零成本跳过，只重跑失败及下游节点；与「↻ 重跑」（整条从头再烧）互补。
            // 同款两段式确认臂（真实烧费操作）。
            if (r.status === 'failed') {
                var resumeBtn = this.accOpBtn('⏩ 续跑', 'primary', function () {
                    if (resumeBtn.dataset.arm === '1') {
                        resumeBtn.dataset.arm = '';
                        resumeBtn.textContent = '⏩ 续跑';
                        resumeBtn.classList.remove('af-rr-danger');
                        if (resumeBtn._armTimer) { clearTimeout(resumeBtn._armTimer); resumeBtn._armTimer = null; }
                        resumeBtn.disabled = true;
                        apiPost(API + '/resume-run', { run_id: parseInt(r.run_id, 10) }).then(function (res) {
                            resumeBtn.disabled = false;
                            if (res && res.success) {
                                notify('续跑已启动：保留已完成节点成果，从失败节点继续');
                                self.loadRuns();
                            } else {
                                notify((res && res.msg) || '续跑启动失败', 'error');
                            }
                        }).catch(function () {
                            resumeBtn.disabled = false;
                            notify('续跑请求失败', 'error');
                        });
                        return;
                    }
                    resumeBtn.dataset.arm = '1';
                    resumeBtn.textContent = '⚠ 确认续跑？';
                    resumeBtn.classList.add('af-rr-danger');
                    resumeBtn._armTimer = setTimeout(function () {
                        resumeBtn.dataset.arm = '';
                        resumeBtn.textContent = '⏩ 续跑';
                        resumeBtn.classList.remove('af-rr-danger');
                        resumeBtn._armTimer = null;
                    }, 3000);
                });
                resumeBtn.title = '保留已完成节点成果，只重跑失败及下游节点（重跑=整条从头再来）';
                ops.appendChild(resumeBtn);
            }
            // BUG-120（2026-11-30 R52）：重跑是真实烧费的生产操作（单次运行可烧
            // 数百万 tokens），pre-flight verdict=ready 时零确认直接起跑——误触一次
            // 即产生不可逆成本（本轮侦察亲历：探针误点即刻烧出 run#125）。两段式
            // 确认：首点按钮变「确认重跑？」警示态，3 秒内二次点击才进预检链，
            // 超时自动复位——不引入阻塞弹窗（与 BUG-55 歼灭原生 confirm 同向）。
            var rerunBtn = this.accOpBtn('↻ 重跑', '', function () {
                var input = r.input_text || '';
                var rFid = parseInt(r.flow_id, 10) || 0;
                var fire = function () {
                    if (rFid && rFid !== self.flowId) {
                        self._pendingRerun = { flowId: rFid, input: input };
                        self.guardSwitch(function () { self.openFlow(rFid); });
                        return;
                    }
                    self.runPreflight(input);
                };
                if (rerunBtn.dataset.arm === '1') {
                    rerunBtn.dataset.arm = '';
                    rerunBtn.textContent = '↻ 重跑';
                    rerunBtn.classList.remove('af-rr-danger');
                    if (rerunBtn._armTimer) { clearTimeout(rerunBtn._armTimer); rerunBtn._armTimer = null; }
                    fire();
                    return;
                }
                rerunBtn.dataset.arm = '1';
                rerunBtn.textContent = '⚠ 确认重跑？';
                rerunBtn.classList.add('af-rr-danger');
                rerunBtn._armTimer = setTimeout(function () {
                    rerunBtn.dataset.arm = '';
                    rerunBtn.textContent = '↻ 重跑';
                    rerunBtn.classList.remove('af-rr-danger');
                    rerunBtn._armTimer = null;
                }, 3000);
            });
            rerunBtn.title = '按原输入重新运行该流程（需二次点击确认——运行真实消耗 tokens）';
            ops.appendChild(rerunBtn);
        }
        if (parseInt(r.session_id, 10) > 0) {
            ops.appendChild(this.accOpBtn('会话', '', function () { self.openRunSession(r); }));
        }
        row.appendChild(ops);
        return row;
    };

    /* 「打开编排」：run 属当前流程→高亮画布；否则切到该流程 */
    FlowApp.prototype.openRunCanvas = function (r) {
        var fid = parseInt(r.flow_id, 10) || 0;
        if (fid === this.flowId) {
            var stage = this.$stage || this.root.querySelector('#flowNodes');
            if (stage) {
                stage.classList.remove('af-stage-flash');
                void stage.offsetWidth;
                stage.classList.add('af-stage-flash');
                setTimeout(function () { stage.classList.remove('af-stage-flash'); }, 1200);
            }
            return;
        }
        this.guardSwitch(function () { this.openFlow(fid); });
    };

    /* 「会话」：跳聊天页深链打开牵头人会话（?session= 已内置支持） */
    FlowApp.prototype.openRunSession = function (r) {
        var sid = parseInt(r.session_id, 10) || 0;
        if (sid <= 0) return;
        window.location.href = '/agent/frontend/chat?session=' + sid;
    };

    FlowApp.prototype.openFlow = function (flowId) {
        var self = this;
        // 记住展开状态，画布被助手更新后重载时还原
        var expMap = {};
        this.nodes.forEach(function (n) { if (n.expanded) expMap[n.node_key] = 1; });
        apiGet(API + '/flow?id=' + flowId).then(function (res) {
            if (!res || !res.success || !res.data) return;
            var f = res.data.flow;
            if (self.flowId !== f.flow_id) {
                // 切换流程：清掉上一流程的运行直播，防串状态
                self.clearLiveNodes();
                // R352 跨流程会话串台修复：live 会话绑定（sessionId/nodeKey/agents/轮询游标）
                // 全部属于上一流程的节点实例——不重置的话 discover 轮询继续按旧
                // flowId+nodeKey 探测，面板周期性跳回上一个流程的智能体会话（用户实证）。
                // 人类习惯语义：换流程 = 换工作对象，会话面板回到中性 build 助手态等用户重选。
                if (self.chat && (self.chat.mode === 'live' || (self.chat.flowId && self.chat.flowId !== f.flow_id))) {
                    self.stopLivePoll();
                    self.chat = { sessionId: 0, mode: 'build', nodeKey: '', nodeLabel: '', flowId: f.flow_id, busy: false, agentCode: '', agentLabel: '', autoModelCode: '', modelCode: '' };
                    if (self.$chatMsgs) self.$chatMsgs.innerHTML = '';
                    if (self.$chatTitle) self.$chatTitle.textContent = '';
                    if (self.$chatHint) self.$chatHint.textContent = '';
                    self.seedChatEmptyGuide && self.seedChatEmptyGuide();
                    self.paintLiveBar && self.paintLiveBar();
                }
                // 产物管理抽屉/节点观察抽屉是流程级视图——开着就重绑到新流程，
                // 否则停留展示上一流程的产物，用户看到的就是「全部产物/别流程产物」错觉
                if (self.$del && self.$del.classList.contains('open')) {
                    self.openDeliverablesFor(f.flow_id);
                } else {
                    self.closeDeliverables();
                    self._delFlowId = 0;
                }
                if (self.$inspect && self.$inspect.classList.contains('open')) {
                    self.$inspect.classList.remove('open');
                }
            }
            self.flowId = f.flow_id;
            self.flowVersion = f.version;
            self.projectId = parseInt(f.project_id, 10) || 0;
            // 分页定位：目标流程不在当前页时，跳到它所在页，保证行内详情一定可见
            var filteredRows = self.manageFiltered();
            for (var fi = 0; fi < filteredRows.length; fi++) {
                if (parseInt(filteredRows[fi].flow_id, 10) === parseInt(f.flow_id, 10)) {
                    self._mgPage = Math.floor(fi / 10) + 1;
                    break;
                }
            }
            if (self.$project) self.$project.value = String(self.projectId);
            self.$name.value = f.name || '';
            self.$desc.value = f.description || '';
            // 牵头角色回填：角色目录可能尚未加载完成（option 未建），先冻结进
            // _pendingLeadRole，loadRoles 重建下拉后消费（下方兜底同）
            var leadVal = String(parseInt(f.lead_role_id, 10) || 0);
            if (self.$leadRole) {
                self._pendingLeadRole = leadVal;
                self.$leadRole.value = leadVal;
            }
            self.$status.value = f.status || 'draft';
            self.renderStatusChip();
            self.$meta.textContent = 'v' + f.version;
            // 模板继承实例标记（2026-12-07）：source_template_id>0 禁止复制；
            // has_unresolved_vars=1 时运行按钮前置拦截引导变量补全
            self.sourceTemplateId = parseInt(f.source_template_id, 10) || 0;
            self.hasUnresolvedVars = parseInt(f.has_unresolved_vars, 10) === 1;
            // 未解析变量清单：graph 文本中出现但 vars_json 未覆盖的 {var}
            self._unresolvedVars = self._scanUnresolvedVars(f);
            self.paintTemplateBadge();
            // BUG-36：流程加载完成必须重置撤销/重做栈——栈快照属于上一流程，
            // 不切干净的话用户在画布 A 按 Ctrl+Z 会把流程 B 的快照灌进 A 并立即自动保存落库（跨流程污染）
            self._undoStack = [];
            self._redoStack = [];
            self._lastUndoSig = '';
            self.paintUndoRedo();
            self.nodes = ((f.graph && f.graph.nodes) || []).map(function (n) {
                var key = n.node_key || ('node_' + Math.random().toString(36).slice(2, 8));
                return {
                    node_key: key,
                    node_type: n.node_type === 'flow' ? 'flow' : 'role',
                    role_id: parseInt(n.role_id, 10) || 0,
                    flow_id: parseInt(n.flow_id, 10) || 0,
                    agent_code: n.agent_code || '',
                    prompt_override: n.prompt_override || '',
                    output_contract: n.output_contract || '',
                    model_code: n.model_code || '',
                    skill_codes: self.normalizeSkillCodes(n.skill_codes),
                    label: n.label || '',
                    // 三态：null=自动巡检节奏、显式 0=不巡检、>0=自定义秒数
                    inspect_interval: (n.inspect_interval === null || n.inspect_interval === undefined || n.inspect_interval === '')
                        ? null : (parseInt(n.inspect_interval, 10) || 0),
                    max_iterations: (n.max_iterations === null || n.max_iterations === undefined || n.max_iterations === '')
                        ? null : (parseInt(n.max_iterations, 10) || 0),
                    requires_input: parseInt(n.requires_input, 10) ? 1 : 0,
                    input_prompt: n.input_prompt || '',
                    x: (n.x === null || n.x === undefined) ? null : parseFloat(n.x),
                    y: (n.y === null || n.y === undefined) ? null : parseFloat(n.y),
                    expanded: !!expMap[key],
                };
            });
            self.ensurePositions();
            self.savedSig = self.graphSig();
            self.savedMetaSig = self.metaSig();
            self.applyAnomalyData(res.data.anomalies, res.data.locks);
            self.renderCanvas();
            // 脱壳节点 worker 守护：节点集齐了才谈得上按渠道 spawn（切流程时旧渠道
            // worker 仍指向老 node_key——terminate 重来，渠道错配白认领）
            Object.keys(self._nodeWorkers || {}).forEach(function (k) {
                try { self._nodeWorkers[k].terminate(); } catch (eT) {}
                delete self._nodeWorkers[k];
            });
            self.syncDetachedNodeWorkers();
            // BUG-23 同链：节点到齐后重刷 tab 禁用态——paintChatTabs 的
            // 「画布还没有节点」判定读 self.nodes，流程加载前跑的 paint
            // 已按空画布禁用，不重刷则永远不可点（2026-11-28 实测）
            self.paintChatTabs();
            self.renderManage();
            self._runsPage = 1;
            self.loadRuns();
            self.loadRoles();
            self.hideStaleBadge();
            self.showDetail('流程详情 · ' + (f.name || ('#' + f.flow_id)));
            // BUG-309：窄屏首视 fit——detail 展开后布局才稳定，rAF 后量 stage 实宽
            if (window.requestAnimationFrame) {
                window.requestAnimationFrame(function () { self.fitToNodesIfNarrow(); });
            } else {
                self.fitToNodesIfNarrow();
            }
            // 打开即查一次运行直播：进行中流程不用等 4s 轮询才亮节点
            self.pollActiveRun();
            // 轮询循环挂在画布生命周期（而非 openChat）：画布本身就是运行观察面，
            // 用户不打开右侧智能体面板也必须看到节点状态流转（2026-11-28 实测：
            // 不开面板时 _pollTimer 从未启动，重跑后 liveNodeInfo 永远空、live 行缺失）
            self.startVersionPoll();
            // BUG-84 跨流程重跑接力：runRow 的「↻ 重跑」在非当前流程时挂起
            // 待跑意图，流程加载完成的这一刻消费——预检/门禁/缺参收集链不变。
            if (self._pendingRerun && parseInt(self._pendingRerun.flowId, 10) === parseInt(f.flow_id, 10)) {
                var pr = self._pendingRerun;
                self._pendingRerun = null;
                self.runPreflight(pr.input);
            }
            // 会话「返回流程」深链：画布就绪后定位并闪示目标节点
            if (self._deepNodeKey) {
                self.flashNode(self._deepNodeKey);
                self._deepNodeKey = '';
            }
        });
    };

    /* 深链节点高亮：滚动到节点并持续强调 8s（跨画布重渲染重贴类，不改变选中/编辑状态） */
    FlowApp.prototype.flashNode = function (nodeKey) {
        var host = this.$world || document;
        var key = String(nodeKey).replace(/"/g, '\\"');
        var until = Date.now() + 8000;
        var tick = function () {
            var card = host.querySelector('.af-nodebox[data-key="' + key + '"]');
            if (card && !card.classList.contains('af-node-flash')) {
                card.classList.add('af-node-flash');
                try { card.scrollIntoView({ block: 'center', behavior: 'smooth' }); } catch (e) {}
            }
            if (Date.now() < until) {
                setTimeout(tick, 500);
            } else if (card) {
                card.classList.remove('af-node-flash');
            }
        };
        tick();
    };

    FlowApp.prototype.newFlow = function () {
        this.flowId = 0;
        this.flowVersion = 0;
        this.projectId = 0;
        if (this.$project) this.$project.value = '0';
        this.$name.value = '';
        this.$desc.value = '';
        this.$status.value = 'draft';
        this.renderStatusChip();
        this.$meta.textContent = '';
        this.nodes = [];
        this.savedSig = '';
        this.savedMetaSig = this.metaSig();
        // 新建空白流程同样是流程切换：撤销栈清空（BUG-36 同链）
        this._undoStack = [];
        this._redoStack = [];
        this._lastUndoSig = '';
        this.paintUndoRedo();
        this.anomalies = {};
        this.locks = [];
        this.hideLog();
        this.hideStaleBadge();
        this.clearLiveNodes();
        // 新建流程时产物/观察抽屉同样失效（它们是流程级视图）
        this.closeDeliverables();
        this._delFlowId = 0;
        if (this.$inspect && this.$inspect.classList.contains('open')) {
            this.$inspect.classList.remove('open');
        }
        this.renderCanvas();
        this.renderManage();
        this.$runs.innerHTML = '';
        this.$runs.style.display = 'none';
        this.loadRoles();
        this.showDetail('流程详情 · 新建流程');
    };

    /* ---------- 流程模板：推荐 → 继承 → 变量补全（2026-12-07 模板继承立法） ---------- */

    /**
     * 新建流程入口：先推荐模板，无推荐则回退空白流程。
     * 模板实例禁止手动复制——唯一生成路径是本推荐/继承链。
     */
    FlowApp.prototype.showTemplateRecommendModal = function () {
        var self = this;
        var projectId = parseInt(this.$project && this.$project.value, 10) || 0;
        apiPost('/agent/api/v1/flow-template/recommend', {
            context: { project_id: projectId, intent: '' },
            limit: 3,
        }).then(function (res) {
            var recs = (res && res.recommendations) || [];
            if (!recs.length) {
                self.newFlow();
                return;
            }
            self.showTemplatePicker(recs, projectId);
        }).catch(function () {
            // 推荐服务不可用时降级为空白新建，不阻断用户
            self.newFlow();
        });
    };

    FlowApp.prototype.showTemplatePicker = function (recs, projectId) {
        var self = this;
        var overlay = el('div', 'af-tpl-overlay');
        var box = el('div', 'af-tpl-box');
        box.appendChild(el('div', 'af-tpl-title', '选择流程模板'));
        var list = el('div', 'af-tpl-list');
        recs.forEach(function (rec, i) {
            var card = el('div', 'af-tpl-card' + (i === 0 ? ' af-tpl-card-top' : ''));
            var head = el('div', 'af-tpl-card-head');
            head.appendChild(el('span', 'af-tpl-card-name', (i === 0 ? '★ ' : '') + rec.name));
            head.appendChild(el('span', 'af-tpl-card-score', '匹配 ' + rec.score));
            card.appendChild(head);
            if (rec.why) card.appendChild(el('div', 'af-tpl-card-why', rec.why));
            if (rec.gaps && rec.gaps.length) {
                card.appendChild(el('div', 'af-tpl-card-gaps', '缺口：' + rec.gaps.join('、')));
            }
            var btn = el('button', 'af-tpl-inherit', i === 0 ? '继承此模板（推荐）' : '继承此模板');
            btn.type = 'button';
            btn.addEventListener('click', function () {
                overlay.remove();
                self.inheritTemplate(rec.template_id, projectId);
            });
            card.appendChild(btn);
            list.appendChild(card);
        });
        box.appendChild(list);
        var foot = el('div', 'af-tpl-foot');
        var blankBtn = el('button', 'af-tpl-blank', '从零创建');
        blankBtn.type = 'button';
        blankBtn.addEventListener('click', function () {
            overlay.remove();
            self.newFlow();
        });
        foot.appendChild(blankBtn);
        box.appendChild(foot);
        overlay.appendChild(box);
        overlay.addEventListener('click', function (e) { if (e.target === overlay) overlay.remove(); });
        document.body.appendChild(overlay);
    };

    FlowApp.prototype.inheritTemplate = function (templateId, projectId) {
        var self = this;
        apiPost('/agent/api/v1/flow-template/instantiate', {
            template_id: templateId,
            project_id: projectId || 0,
            user_vars: {},
            context: {},
        }).then(function (res) {
            if (!res || res.error) { notify((res && res.error) || '继承失败'); return; }
            var flowId = res.flow_id;
            var unresolved = res.unresolved_vars || [];
            if (unresolved.length) {
                self.showVariableWizard(flowId, unresolved);
                return;
            }
            notify('流程已从模板生成', 'success');
            self.init();
            self.guardSwitch(function () { this.openFlow(flowId); });
        }).catch(notifyNetFail('继承'));
    };

    /**
     * 变量补全向导：模板实例生成后若有未解析 {var}，逐项向用户收集。
     * unresolvedVars 为空时回退到服务端 unresolved_vars ∪ 前端 graph 扫描，
     * 覆盖 quickRun 等未携带变量名单的入口。
     */
    FlowApp.prototype.showVariableWizard = function (flowId, unresolvedVars) {
        var self = this;
        if ((!unresolvedVars || !unresolvedVars.length) && flowId) {
            apiGet(API + '/flow?id=' + flowId).then(function (flowRes) {
                var flow = flowRes && (flowRes.flow || flowRes.data || flowRes);
                var names = self._scanUnresolvedVars(flow || {});
                self._showVariableWizardInner(flowId, names, flow);
            }).catch(function () {
                self._showVariableWizardInner(flowId, unresolvedVars || [], null);
            });
            return;
        }
        self._showVariableWizardInner(flowId, unresolvedVars || [], null);
    };

    FlowApp.prototype._showVariableWizardInner = function (flowId, unresolvedVars, prefetchedFlow) {
        var self = this;
        // 先取流程详情拿 source_template_id，再取模板 vars/params 定义
        var flowP = prefetchedFlow
            ? Promise.resolve({ flow: prefetchedFlow })
            : apiGet(API + '/flow?id=' + flowId);
        flowP.then(function (flowRes) {
            var flow = flowRes && (flowRes.flow || flowRes.data || flowRes);
            var tplId = flow && (flow.source_template_id || 0);
            if (!tplId) { self.renderVarForm(flowId, unresolvedVars, {}); return; }
            apiGet('/agent/api/v1/flow-template/get?id=' + tplId).then(function (tplRes) {
                var tpl = tplRes && tplRes.template;
                var tj = (tpl && tpl.template_json) || {};
                var defs = {};
                var vars = tj.vars || {}, params = tj.params || {};
                Object.keys(vars).forEach(function (k) { defs[k] = vars[k]; });
                Object.keys(params).forEach(function (k) { if (!defs[k]) defs[k] = params[k]; });
                self.renderVarForm(flowId, unresolvedVars, defs);
            }).catch(function () { self.renderVarForm(flowId, unresolvedVars, {}); });
        }).catch(function () { self.renderVarForm(flowId, unresolvedVars, {}); });
    };

    FlowApp.prototype.renderVarForm = function (flowId, unresolvedVars, defs) {
        var self = this;
        var overlay = el('div', 'af-tpl-overlay');
        var box = el('div', 'af-tpl-box af-tpl-varbox');
        box.appendChild(el('div', 'af-tpl-title', '补全流程变量'));
        box.appendChild(el('div', 'af-tpl-sub', '以下变量来自模板占位符，填写后流程才能运行'));
        var form = el('div', 'af-tpl-varform');
        var inputs = {};
        unresolvedVars.forEach(function (name) {
            var def = defs[name] || {};
            var row = el('div', 'af-tpl-varrow');
            var label = el('label', 'af-tpl-varlabel', (def.label || def.note || name) + (def.type ? '（' + def.type + '）' : ''));
            var input = document.createElement('input');
            input.type = 'text';
            input.className = 'af-tpl-varinput';
            input.placeholder = def.default || ('请输入 ' + name);
            input.dataset.var = name;
            row.appendChild(label);
            row.appendChild(input);
            form.appendChild(row);
            inputs[name] = input;
        });
        box.appendChild(form);
        var foot = el('div', 'af-tpl-foot');
        var saveBtn = el('button', 'af-tpl-save', '保存并继续');
        saveBtn.type = 'button';
        saveBtn.addEventListener('click', function () {
            var userVars = {};
            Object.keys(inputs).forEach(function (k) {
                var v = inputs[k].value.trim();
                if (v !== '') userVars[k] = v;
            });
            saveBtn.disabled = true;
            apiPost('/agent/api/v1/flow-template/resolve-vars', { flow_id: flowId, user_vars: userVars }).then(function (res) {
                saveBtn.disabled = false;
                if (!res || res.error) { notify((res && res.error) || '保存失败'); return; }
                if (res.resolved) {
                    overlay.remove();
                    notify('变量已补全', 'success');
                    self.init();
                    self.guardSwitch(function () { this.openFlow(flowId); });
                } else {
                    notify('仍有未解析变量：' + (res.missing || []).join('、'));
                }
            }).catch(function () { saveBtn.disabled = false; notifyNetFail('保存')(); });
        });
        foot.appendChild(saveBtn);
        var laterBtn = el('button', 'af-tpl-blank', '稍后填写');
        laterBtn.type = 'button';
        laterBtn.addEventListener('click', function () {
            overlay.remove();
            self.init();
            self.guardSwitch(function () { this.openFlow(flowId); });
        });
        foot.appendChild(laterBtn);
        box.appendChild(foot);
        overlay.appendChild(box);
        document.body.appendChild(overlay);
    };

    /* ---------- 布局 ---------- */

    FlowApp.prototype.ensurePositions = function () {
        var need = this.nodes.some(function (n) { return n.x === null || n.x === undefined || n.y === null || n.y === undefined; });
        if (need) this.autoLayout(true);
    };

    FlowApp.prototype.autoLayout = function (silent) {
        // 水平链式：每行最多 4 个，蛇形换行
        if (!silent) this._pushUndo();
        var perRow = 4;
        this.nodes.forEach(function (n, i) {
            var row = Math.floor(i / perRow);
            var col = i % perRow;
            var dir = row % 2 === 1 ? (perRow - 1 - col) : col; // 蛇形
            n.x = WORLD_PAD + dir * (NODE_W + NODE_GAP_X);
            n.y = WORLD_PAD + row * 240;
            // BUG-281：不再暴力折叠 expanded——排列是布局操作不是 UI 状态操作，
            // 用户正在编辑的展开卡不应被布局重排打断（编辑态丢失零警告）。
        });
        if (!silent) {
            this.renderCanvas();
            this.queueAutoSave(true);
        }
    };

    FlowApp.prototype.nodeBox = function (n) {
        var card = document.querySelector('.af-nodebox[data-key="' + n.node_key + '"]');
        if (!card) return null;
        /* BUG-288：offsetWidth/Height 在 CSS zoom 下返回的是**布局尺寸**（缩放前真值），
           实测裁决（ch156 受控实验：zoom 1.5/0.7 容器内 200px 元素 offsetWidth 恒 200，
           仅 getBoundingClientRect 缩放 300/140）——此前误判为缩放后尺寸除回 zoom，
           连线端点以 w/2,h/2 锚定卡缘：zoom 越大锚点越偏离节点（zoom 1.4 偏移 29%），
           视觉上连线「脱钩」漂在空中。布局尺寸即连线坐标系（世界坐标未缩放），直接用。
           注：拖拽位移除 zoom（L2760）是另一回事——clientX 是屏幕像素必须换算，正确。 */
        return {
            x: parseFloat(card.style.left) || 0,
            y: parseFloat(card.style.top) || 0,
            w: card.offsetWidth || NODE_W,
            h: card.offsetHeight || 60,
        };
    };

    /* ---------- 画布渲染 ---------- */

    FlowApp.prototype.renderCanvas = function () {
        var self = this;
        // 只清节点卡片与「+」按钮，保留 SVG 连线层
        this.$world.querySelectorAll('.af-nodebox,.af-add-fab').forEach(function (n) {
            if (n._wmpDestroy) n._wmpDestroy();
            n.remove();
        });
        this._wmpPickers = [];
        if (this.$edges) {
            while (this.$edges.firstChild) this.$edges.removeChild(this.$edges.firstChild);
        }
        if (this.$empty) this.$empty.style.display = this.nodes.length ? 'none' : '';
        this.updateRunBtn();
        this._worldShrinkOk = true;
        if (!this.nodes.length) {
            this.sizeWorld(600, 260);
            // 空画布也要能加第一个节点：FAB 落在世界原点
            var addBtn0 = el('button', 'af-add-fab', '+');
            addBtn0.type = 'button';
            addBtn0.title = '添加节点';
            addBtn0.style.left = WORLD_PAD + 'px';
            addBtn0.style.top = (WORLD_PAD + 8) + 'px';
            addBtn0.addEventListener('click', function () { self.addNode(); });
            this.$world.appendChild(addBtn0);
            this._worldShrinkOk = false;
            return;
        }

        // 世界尺寸：renderCanvas 重算允许收缩（拖回原点后不留大片空白）；
        // growWorld 走 sizeWorld 时 _worldShrinkOk=false 仍只增不减
        this._worldShrinkOk = true;
        var minW = 600, minH = 240;
        var maxX = minW, maxY = minH;
        this.nodes.forEach(function (n) {
            maxX = Math.max(maxX, (n.x || 0) + NODE_W + 160);
            maxY = Math.max(maxY, (n.y || 0) + 320);
        });
        this.sizeWorld(maxX + WORLD_PAD, maxY + WORLD_PAD);
        this._worldShrinkOk = false;

        // 节点
        this.nodes.forEach(function (n, idx) {
            var card = self.buildNodeCard(n, idx);
            card.style.left = (n.x || 0) + 'px';
            card.style.top = (n.y || 0) + 'px';
            self.$world.appendChild(card);
            self.bindNodeDrag(card, n);
        });

        // 末尾「+」按钮
        var last = this.nodes[this.nodes.length - 1];
        var addBtn = el('button', 'af-add-fab', '+');
        addBtn.type = 'button';
        addBtn.title = '添加节点';
        addBtn.style.left = ((last.x || 0) + NODE_W + 40) + 'px';
        addBtn.style.top = ((last.y || 0) + 8) + 'px';
        addBtn.addEventListener('click', function () { self.addNode(); });
        this.$world.appendChild(addBtn);

        this.drawEdges();
        this.paintChatBoundNode();
        // 卡片重建后重画运行直播状态（DOM 被重建，liveNodeInfo 数据还在）
        this.applyLiveNodes();
    };

    FlowApp.prototype.sizeWorld = function (w, h) {
        // 世界尺寸只增不减曾导致拖出后大片空白无法收缩——改为「向上取 max 但下限
        // 跟随实际内容」：拖拽/渲染时仍可 growWorld 扩张，但 renderCanvas 重算时按需缩回
        var curW = parseFloat(this.$world.style.width) || 0;
        var curH = parseFloat(this.$world.style.height) || 0;
        var needW = Math.max(w, 600);
        var needH = Math.max(h, 240);
        // 渲染路径（renderCanvas）传的是精确内容边界：允许缩小
        // growWorld 路径传的是当前 max+扩展：只增不减
        if (this._worldShrinkOk) {
            this.$world.style.width = needW + 'px';
            this.$world.style.height = needH + 'px';
        } else {
            this.$world.style.width = Math.max(curW, needW) + 'px';
            this.$world.style.height = Math.max(curH, needH) + 'px';
        }
        var ew = this._worldShrinkOk ? needW : Math.max(curW, needW);
        var eh = this._worldShrinkOk ? needH : Math.max(curH, needH);
        if (this.$edges) {
            this.$edges.setAttribute('width', ew);
            this.$edges.setAttribute('height', eh);
            this.$edges.style.width = ew + 'px';
            this.$edges.style.height = eh + 'px';
        }
    };

    FlowApp.prototype.drawEdges = function () {
        var self = this;
        if (this._edgeRaf) return;
        this._edgeRaf = requestAnimationFrame(function () {
            self._edgeRaf = 0;
            self._drawEdgesNow();
        });
    };

    FlowApp.prototype._drawEdgesNow = function () {
        if (!this.$edges) return;
        while (this.$edges.firstChild) this.$edges.removeChild(this.$edges.firstChild);
        if (!this.nodes.length) return;

        // marker 定义
        var defs = svgEl('defs');
        var marker = svgEl('marker', {
            id: 'afArrow', viewBox: '0 0 10 10', refX: '9', refY: '5',
            markerWidth: '7', markerHeight: '7', orient: 'auto-start-reverse',
        });
        marker.appendChild(svgEl('path', { d: 'M0,0 L10,5 L0,10 z', fill: '#8a8177' }));
        defs.appendChild(marker);
        // 反向箭头（汇报线）：marker-start 用，朝左
        var markerBack = svgEl('marker', {
            id: 'afArrowBack', viewBox: '0 0 10 10', refX: '1', refY: '5',
            markerWidth: '7', markerHeight: '7', orient: 'auto-start-reverse',
        });
        markerBack.appendChild(svgEl('path', { d: 'M10,0 L0,5 L10,10 z', fill: '#8a8177' }));
        defs.appendChild(markerBack);
        this.$edges.appendChild(defs);

        var self = this;
        // 计算每条连线的状态着色：基于源节点（from）的运行/异常态
        var edgeStyle = function (fromKey, toKey) {
            var infoFrom = (self.liveNodeInfo || {})[fromKey];
            var anomalyFrom = (self.anomalies || {})[fromKey];
            var infoTo = (self.liveNodeInfo || {})[toKey];
            // active：from 或 to 在 running
            if ((infoFrom && infoFrom.status === 'running') || (infoTo && infoTo.status === 'running')) {
                return { stroke: '#d9b25f', width: '2', dash: '', cls: 'active' };
            }
            // failed：from 失败
            if (infoFrom && infoFrom.status === 'failed') {
                return { stroke: '#e57373', width: '1.5', dash: '4 3', cls: 'failed' };
            }
            // blocked：from 异常
            if (anomalyFrom) {
                return { stroke: '#d97757', width: '1.5', dash: '4 3', cls: 'blocked' };
            }
            // done：from 完成
            if (infoFrom && infoFrom.status === 'done') {
                return { stroke: '#7fb98a', width: '1.5', dash: '', cls: 'done' };
            }
            // 默认静态
            return { stroke: '#3a3733', width: '1.5', dash: '', cls: '' };
        };

        for (var i = 0; i < this.nodes.length - 1; i++) {
            var a = this.nodeBox(this.nodes[i]);
            var b = this.nodeBox(this.nodes[i + 1]);
            if (!a || !b) continue;
            var x1 = a.x + a.w, y1 = a.y + a.h / 2;
            var x2 = b.x, y2 = b.y + b.h / 2;
            // 贝塞尔：控制点水平偏移 = 距离 × 30%（DESIGN §4.3）
            var dx = Math.max(40, (x2 - x1) * 0.3);
            var d = 'M ' + x1 + ' ' + y1 + ' C ' + (x1 + dx) + ' ' + y1 + ', ' + (x2 - dx) + ' ' + y2 + ', ' + x2 + ' ' + y2;
            var sty = edgeStyle(this.nodes[i].node_key, this.nodes[i + 1].node_key);
            // 起点圆点
            this.$edges.appendChild(svgEl('circle', {
                cx: x1, cy: y1, r: 3, fill: '#d97757',
            }));
            // 主路径
            var attrs = {
                d: d, fill: 'none', stroke: sty.stroke, 'stroke-width': sty.width,
                'marker-end': 'url(#afArrow)',
                'class': 'af-edge' + (sty.cls ? ' ' + sty.cls : ''),
            };
            if (sty.dash) attrs['stroke-dasharray'] = sty.dash;
            this.$edges.appendChild(svgEl('path', attrs));
        }
    };

    /* ---------- 节点卡片 ---------- */

    /* 内置角色 emoji 兜底表 */
    var AF_ROLE_EMOJI = {
        'pm': '📋', 'product-manager': '📋',
        'designer': '🎨',
        'engineer': '🔧', 'eng': '🔧',
        'qa': '✅', 'tester': '✅',
        'team-lead': '👑', 'leader': '👑',
        'default': '🤖',
    };

    /* 角色 emoji/头像/首字符 三层兜底 */
    FlowApp.prototype.nodeAvatarFor = function (node) {
        var role = null;
        (this.roles || []).forEach(function (r) { if (r.role_id === node.role_id) role = r; });
        if (!role) return { kind: 'emoji', value: AF_ROLE_EMOJI['default'] };
        if (role.emoji) return { kind: 'emoji', value: role.emoji };
        if (role.avatar) return { kind: 'img', value: role.avatar };
        var code = (role.code || '').toLowerCase();
        if (AF_ROLE_EMOJI[code]) return { kind: 'emoji', value: AF_ROLE_EMOJI[code] };
        var ch = (role.name || '?').charAt(0).toUpperCase();
        return { kind: 'char', value: ch };
    };

    /* 节点状态徽章派生：返回 {cls, text, title?}
       收起态卡片只回答一个问题——「这个节点现在怎么样了」：徽章是唯一浮层信号，
       语义扩展：↻n 重试计数（失败↻2/完成↻2）、阻塞吸收文件锁异常。
       优先级：liveNodeInfo（DB 轮询终态/运行态） > sseOverlay（本窗口流事件即时态） > 异常/排队/空闲 */
    FlowApp.prototype.deriveNodeBadge = function (nodeKey) {
        var node = null;
        (this.nodes || []).forEach(function (n) { if (n.node_key === nodeKey) node = n; });
        if (!node) return { cls: 'st-idle', text: '空闲' };
        var info = (this.liveNodeInfo || {})[nodeKey];
        var sse = (this._sseNodeState || {})[nodeKey];
        var anomaly = (this.anomalies || {})[nodeKey];
        var retrySuffix = function (inf) {
            var rc = inf ? (parseInt(inf.retry_count, 10) || 0) : 0;
            return rc > 0 ? '↻' + rc : '';
        };
        if (info && info.status === 'running') return { cls: 'st-running', text: '执行中' };
        // 未解决的文件锁是进行中异常，优先于终态/排队呈现（产品原则：异常必须在节点卡上可见）
        if (anomaly) {
            var d = anomaly.detail || {};
            var waitedMin = d.waited_seconds ? Math.round(d.waited_seconds / 60) : 0;
            return {
                cls: 'st-blocked',
                text: '⚠ 阻塞',
                title: '文件锁等待异常'
                    + (waitedMin ? '（已等约 ' + waitedMin + ' 分钟）' : '')
                    + (d.path ? '\n文件：' + d.path : '')
                    + (d.side === 'holder' ? '\n角色：持锁方（对方长时间未释放）' : '\n角色：等待方（等待超时）'),
            };
        }
        if (info && info.status === 'done') return { cls: 'st-done', text: '完成' + retrySuffix(info) };
        if (info && info.status === 'failed') return { cls: 'st-failed', text: '失败' + retrySuffix(info) };
        // BUG-71：取消≠失败——协作停止节点灰色呈现，不与失败红色混淆
        if (info && info.status === 'cancelled') return { cls: 'st-skipped', text: '已取消', title: '协作停止（用户取消或系统收割），非执行失败' };
        if (info && (info.status === 'skipped' || info.status === 'pending')) return { cls: 'st-queued', text: info.status === 'skipped' ? '跳过' : '排队' };
        if (!info && sse === 'running') return { cls: 'st-running', text: '执行中' };
        if (!info && sse === 'done') return { cls: 'st-done', text: '完成' };
        if (!info && sse === 'error') return { cls: 'st-failed', text: '失败' };
        if (this._liveActive && !info) return { cls: 'st-queued', text: '排队' };
        // fail-fast 可视语义：本次 run 中上游有节点失败、本节点 node_run 从未创建——
        // 不能显示「空闲」（像没跑过一样，用户误读为下游还完成了），明示「上游失败·未执行」
        if (!this._liveActive && !info && this._liveRunStatus === 'failed') {
            var hasFailedUpstream = false;
            for (var k in this.liveNodeInfo) {
                if (this.liveNodeInfo[k] && this.liveNodeInfo[k].status === 'failed') { hasFailedUpstream = true; break; }
            }
            if (hasFailedUpstream) return { cls: 'st-skipped', text: '未执行·上游失败', title: 'fail-fast：上游节点失败，流程已终止，本节点未执行' };
        }
        if (!this._liveActive && !node.role_id && node.node_type !== 'flow') return { cls: 'st-zz', text: 'zZ' };
        return { cls: 'st-idle', text: '空闲' };
    };

    /* 增量刷新单个节点的徽章（applyLiveNodes/异常数据/SSE 事件等状态变化时调） */
    FlowApp.prototype.updateNodeBadge = function (nodeKey) {
        var badge = this.nodeBadgeEls[nodeKey];
        if (!badge) return;
        var st = this.deriveNodeBadge(nodeKey);
        badge.className = 'af-nodebox-badge ' + st.cls;
        badge.textContent = st.text;
        if (st.title) badge.title = st.title;
        else badge.removeAttribute('title');
    };

    FlowApp.prototype.buildNodeCard = function (node, idx) {
        var self = this;
        var card = el('div', 'af-nodebox' + (node.expanded ? ' is-open' : ''));
        card.dataset.key = node.node_key;
        card.dataset.idx = idx;

        // 头部（收起/展开共用）：avatar + head-main(#n 序号灰字+标题+副标题) + 徽章 + hover 操作组 + caret
        // 降噪（产品原则：收起态只回答「这个节点现在怎么样了」）：
        //  序号浮块/▶■起止角标/旧 status DOM/⚠独立徽标/模型 pill 已移除——
        //  序号改标题前灰字；阻塞并入徽章；模型归副标题 title 悬浮与抽屉头部；
        //  配置细节归展开态，执行细节归观察抽屉。
        var head = el('div', 'af-nodebox-head');
        // 头像
        var avatarMeta = this.nodeAvatarFor(node);
        var avatarEl = el('div', 'af-nodebox-avatar');
        if (avatarMeta.kind === 'img') {
            var img = document.createElement('img');
            img.className = 'af-nodebox-avatar-img';
            img.src = avatarMeta.value;
            img.alt = '';
            avatarEl.appendChild(img);
        } else {
            avatarEl.textContent = avatarMeta.value;
            if (avatarMeta.kind === 'char') avatarEl.classList.add('af-avatar-fallback');
        }
        head.appendChild(avatarEl);
        // 中央列（点击触发区）：title(序号灰字前缀) + subtitle(模型归 title 悬浮)
        var headMain = el('div', 'af-nodebox-head-main af-nodebox-head-trigger');
        headMain.title = '点击查看节点详情';
        var title = el('span', 'af-nodebox-title');
        var idxSpan = el('span', 'af-nodebox-idx-inline', '#' + (idx + 1) + ' ');
        title.appendChild(idxSpan);
        var titleText = document.createElement('span');
        titleText.className = 'af-nodebox-title-text';
        titleText.textContent = this.nodeTitle(node, idx);
        title.appendChild(titleText);
        headMain.appendChild(title);
        // 副标题：角色名（或子流程）；执行模型移出卡头 → title 悬浮透出
        var subtitle = '';
        if (node.node_type === 'flow') {
            subtitle = node.flow_id ? this.flowName(node.flow_id) : '未配置子流程';
        } else if (node.role_id) {
            var roleObj = null;
            (this.roles || []).forEach(function (r) { if (r.role_id === node.role_id) roleObj = r; });
            subtitle = roleObj ? roleObj.name : ('#' + node.role_id);
        } else {
            subtitle = '未绑定角色';
        }
        var subEl = el('span', 'af-nodebox-subtitle', subtitle);
        var modelCode = node.model_code || '';
        if (!modelCode && node.role_id) {
            (this.roles || []).forEach(function (r) {
                if (r.role_id === node.role_id && r.default_model) modelCode = r.default_model;
            });
        }
        if (modelCode) {
            subEl.title = '执行模型：' + modelCode;
        }
        headMain.appendChild(subEl);
        // 单击打开节点实时智能体会话面板；双击仍触发 expanded。
        // 判定改用 pointerup 时间戳：原 250ms setTimeout 在触控板/慢速双击下
        // 会把第二次 click 当成新的单击，先开面板再跳回——现在以「距上次
        // pointerup <350ms」为双击，语义更稳
        var lastUpAt = 0;
        headMain.addEventListener('pointerup', function (e) {
            if (e.button !== undefined && e.button !== 0) return;
            var now = Date.now();
            var isDbl = (now - lastUpAt) < 350;
            lastUpAt = now;
            if (isDbl) {
                self._headClickTimer && clearTimeout(self._headClickTimer);
                self._headClickTimer = null;
                node.expanded = !node.expanded;
                self.renderCanvas();
                return;
            }
            // 单击延迟到 pointerup 后 300ms 判定，给双击留窗口
            if (self._headClickTimer) clearTimeout(self._headClickTimer);
            self._headClickTimer = setTimeout(function () {
                self._headClickTimer = null;
                if (node.node_type !== 'flow') {
                    self.openNodeLive(node.node_key);
                } else {
                    self.openNodeInspect(node.node_key);
                }
            }, 300);
        });
        // 双击事件兜底：某些输入法合成事件不发 pointerup 时仍拦截 click 冒泡
        headMain.addEventListener('dblclick', function (e) {
            e.stopPropagation();
            if (self._headClickTimer) { clearTimeout(self._headClickTimer); self._headClickTimer = null; }
        });
        head.appendChild(headMain);
        // 状态徽章（唯一浮层，语义含 ↻重试计数/阻塞吸收文件锁）
        var badgeSt = this.deriveNodeBadge(node.node_key);
        var badge = el('span', 'af-nodebox-badge ' + badgeSt.cls, badgeSt.text);
        if (badgeSt.title) badge.title = badgeSt.title;
        this.nodeBadgeEls[node.node_key] = badge;
        head.appendChild(badge);
        // 卡片操作组（hover 显现，focus-visible 兜底）：领头 ▶ 运行 + 💬 对话
        var hovOps = el('span', 'af-nodebox-hovops');
        // REQ-108：领头节点（线性链首 nodes[0]）▶ 直接运行入口
        if (self.nodes[0] && self.nodes[0].node_key === node.node_key) {
            var runQuick = el('button', 'af-nodebox-runbtn', '\u25b6');
            runQuick.type = 'button';
            runQuick.title = '\u70b9\u51fb\u8fd0\u884c\u6d41\u7a0b\uff08\u53f3\u4fa7\u5c55\u793a\u8fd0\u884c\u8fc7\u7a0b\uff09';
            runQuick.addEventListener('click', function (e) {
                e.stopPropagation();
                self.nodeRunClick(node, e);
            });
            hovOps.appendChild(runQuick);
        }
        // 收起/展开共用：💬 直达对话入口（多智能体时弹出选择）
        if (node.node_type !== 'flow') {
            var chatQuick = el('button', 'af-nodebox-chatbtn', '💬');
            chatQuick.type = 'button';
            chatQuick.title = '与该节点角色对话（多个智能体时可选择）';
            chatQuick.addEventListener('click', function (e) {
                e.stopPropagation();
                self.openNodeChatPicker(node, e);
            });
            hovOps.appendChild(chatQuick);
        }
        // 🔍 观察抽屉入口（执行/产物/异常档案）——单击卡头已改为实时会话面板，
        // 档案类查看走此按钮
        var inspectQuick = el('button', 'af-nodebox-inspectbtn', '🔍');
        inspectQuick.type = 'button';
        inspectQuick.title = '观察档案（执行历史/产物/异常）';
        inspectQuick.addEventListener('click', function (e) {
            e.stopPropagation();
            self.openNodeInspect(node.node_key);
        });
        hovOps.appendChild(inspectQuick);
        if (hovOps.childNodes.length) head.appendChild(hovOps);
        // BUG-283：caret 可点击化——disclosure triangle 视觉惯例下用户必然点它，
        // 此前不响应任何点击=伪 affordance；触屏用户双击不是直觉手势，
        // caret 单击成为触屏唯一可靠的展开路径。
        var caret = el('span', 'af-nodebox-caret', node.expanded ? '▾' : '▸');
        caret.title = node.expanded ? '点击收起节点配置' : '点击展开节点配置（或双击卡头）';
        caret.setAttribute('role', 'button');
        caret.style.cursor = 'pointer';
        caret.style.padding = '4px 7px';
        caret.style.margin = '-4px -7px';
        caret.style.userSelect = 'none';
        caret.addEventListener('pointerup', function (e) {
            e.stopPropagation();
            if (self._headClickTimer) { clearTimeout(self._headClickTimer); self._headClickTimer = null; }
            node.expanded = !node.expanded;
            self.renderCanvas();
        });
        head.appendChild(caret);
        // 卡头语义提示：单击开实时会话/观察档案、双击展开/收起——此前全画布无任何 affordance。
        headMain.title = node.node_type !== 'flow' ? '单击：实时会话 · 双击：展开/收起配置' : '单击：观察档案 · 双击：展开/收起配置';
        card.appendChild(head);
        // 卡头与卡身分隔线（仅展开态显示）
        card.appendChild(el('div', 'af-nodebox-head-sep'));

        // 收起态：preview 仅在警示语义时显示——需输入/未配置子流程/未绑定角色；
        // 执行细节（live 行）由 applyLiveNodes 注入，常态配置提示不再占位
        if (!node.expanded) {
            var warning = '';
            if (node.requires_input) {
                warning = '⚠ 启动前需向用户收集信息';
            } else if (node.node_type === 'flow' && !node.flow_id) {
                warning = '⚠ 未配置子流程，点击展开配置';
            } else if (node.node_type !== 'flow' && !node.role_id) {
                warning = '⚠ 未绑定角色，点击展开配置';
            }
            if (warning) {
                var pv = el('div', 'af-nodebox-preview af-nodebox-preview-warn', warning);
                pv.title = warning + '（点击卡片展开/收起）';
                card.appendChild(pv);
            }
        } else {
            this.buildNodeForm(card, node, idx);
        }
        return card;
    };

    FlowApp.prototype.buildNodeForm = function (card, node, idx) {
        var self = this;
        // 展开态四组 fieldset 分隔（产品原则：配置细节归展开态，分组降噪）：
        //  ①身份（名称/类型/子流程/角色）②执行（智能体/模型/提示词/@资料/输出契约）
        //  ③运行策略（巡检间隔/requires_input）④操作（↑↓删除 + AI 四钮）
        var legend = function (t) { card.appendChild(el('div', 'af-nodebox-legend', t)); };
        legend('身份');

        var nameField = el('div', 'af-field');
        nameField.appendChild(el('label', null, '节点名称'));
        var nameInput = document.createElement('input');
        nameInput.type = 'text';
        nameInput.placeholder = '留空 = ' + (node.node_type === 'flow'
            ? (node.flow_id ? this.flowName(node.flow_id) : '子流程名')
            : (node.role_id ? this.roleName(node.role_id).split(' (')[0] : '选择角色后显示')) + '）';
        nameInput.value = node.label || '';
        nameInput.addEventListener('input', function () {
            node.label = nameInput.value;
            self.refreshNodeTitle(node);
        });
        nameInput.addEventListener('click', function (e) { e.stopPropagation(); });
        nameInput.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
        nameField.appendChild(nameInput);
        card.appendChild(nameField);

        // 节点类型：角色节点 / 子流程节点（把另一个流程当小流程嵌进来）
        var typeField = el('div', 'af-field');
        typeField.appendChild(el('label', null, '节点类型'));
        var typeSel = document.createElement('select');
        [['role', '角色节点'], ['flow', '子流程节点']].forEach(function (pair) {
            var opt = document.createElement('option');
            opt.value = pair[0]; opt.textContent = pair[1];
            typeSel.appendChild(opt);
        });
        typeSel.value = node.node_type === 'flow' ? 'flow' : 'role';
        typeSel.addEventListener('change', function () {
            node.node_type = typeSel.value === 'flow' ? 'flow' : 'role';
            self.renderCanvas();
        });
        typeSel.addEventListener('click', function (e) { e.stopPropagation(); });
        typeField.appendChild(typeSel);
        card.appendChild(typeField);

        if (node.node_type === 'flow') {
            // 子流程选择器：排除当前流程自身（防直接自引用）
            var flowField = el('div', 'af-field');
            flowField.appendChild(el('label', null, '子流程'));
            var fsel = document.createElement('select');
            var fph = document.createElement('option');
            fph.value = ''; fph.textContent = '— 选择要嵌入的流程 —';
            fsel.appendChild(fph);
            self.flows.forEach(function (f) {
                if (self.flowId && f.flow_id === self.flowId) return;
                var opt = document.createElement('option');
                opt.value = f.flow_id;
                opt.textContent = (f.name || ('#' + f.flow_id)) + ' · v' + (f.version || 0);
                fsel.appendChild(opt);
            });
            fsel.value = node.flow_id || '';
            fsel.addEventListener('change', function () {
                node.flow_id = parseInt(fsel.value, 10) || 0;
                self.refreshNodeTitle(node);
            });
            fsel.addEventListener('click', function (e) { e.stopPropagation(); });
            flowField.appendChild(fsel);
            card.appendChild(flowField);
            card.appendChild(el('div', 'af-node-hint', '子流程的最终输出作为本节点输出传给下游；嵌套上限 3 层。'));
        }

        var roleField = el('div', 'af-field');
        roleField.appendChild(el('label', null, node.node_type === 'flow' ? '巡检/归属角色（可选）' : '角色'));
        var sel = document.createElement('select');
        var placeholder = document.createElement('option');
        placeholder.value = ''; placeholder.textContent = node.node_type === 'flow' ? '— 无（不巡检）—' : '— 选择角色 —';
        sel.appendChild(placeholder);
        this.roles.forEach(function (r) {
            var opt = document.createElement('option');
            opt.value = r.role_id;
            opt.textContent = r.name + ' (' + r.code + ')';
            sel.appendChild(opt);
        });
        sel.value = node.role_id || '';
        sel.addEventListener('change', function () {
            node.role_id = parseInt(sel.value, 10) || 0;
            self.refreshNodeTitle(node);
            // 切换角色时若节点尚未显式覆盖技能，提示区刷新角色默认技能数
            try { if (skillHint) skillHint.textContent = self._skillOverrideHint(node); } catch (e) {}
        });
        sel.addEventListener('click', function (e) { e.stopPropagation(); });
        roleField.appendChild(sel);
        card.appendChild(roleField);

        // 节点技能覆盖：空=角色默认；勾选后覆盖角色工具面（FlowRunner skill_codes_mode=replace）
        var skillHint = null;
        if (node.node_type !== 'flow') {
            if (!Array.isArray(node.skill_codes)) node.skill_codes = [];
            var skillField = el('div', 'af-field');
            skillField.appendChild(el('label', null, '技能（节点覆盖）'));
            skillHint = el('div', 'af-node-hint', self._skillOverrideHint(node));
            skillField.appendChild(skillHint);
            var skillBox = el('div', 'af-skill-grid');
            skillBox.style.cssText = 'display:flex;flex-wrap:wrap;gap:6px 10px;max-height:140px;overflow:auto;padding:4px 0;';
            var catalog = (self.skills && self.skills.length) ? self.skills : [];
            if (!catalog.length) {
                skillField.appendChild(el('div', 'af-node-hint', '技能目录未加载——刷新页面后重试'));
            } else {
                var selected = {};
                (node.skill_codes || []).forEach(function (c) { selected[c] = 1; });
                catalog.forEach(function (sk) {
                    var code = String(sk.code || '');
                    if (!code) return;
                    var lab = document.createElement('label');
                    lab.style.cssText = 'display:inline-flex;align-items:center;gap:4px;font-size:12px;cursor:pointer;';
                    lab.title = (sk.description || sk.name || code);
                    var cb = document.createElement('input');
                    cb.type = 'checkbox';
                    cb.value = code;
                    cb.checked = !!selected[code];
                    cb.addEventListener('change', function () {
                        var next = [];
                        skillBox.querySelectorAll('input[type=checkbox]').forEach(function (x) {
                            if (x.checked) next.push(x.value);
                        });
                        node.skill_codes = next;
                        skillHint.textContent = self._skillOverrideHint(node);
                        self.queueAutoSave();
                    });
                    cb.addEventListener('click', function (e) { e.stopPropagation(); });
                    lab.appendChild(cb);
                    lab.appendChild(document.createTextNode(sk.name ? (sk.name + ' · ' + code) : code));
                    lab.addEventListener('click', function (e) { e.stopPropagation(); });
                    skillBox.appendChild(lab);
                });
                skillField.appendChild(skillBox);
                var skillBtns = el('div', 'af-node-sub');
                var fromRole = el('button', 'af-import-btn', '从角色导入');
                fromRole.type = 'button';
                fromRole.title = '把当前角色默认技能写入本节点覆盖清单';
                fromRole.addEventListener('click', function (e) {
                    e.stopPropagation();
                    var rs = self.roleSkills(node.role_id);
                    node.skill_codes = rs.slice();
                    skillBox.querySelectorAll('input[type=checkbox]').forEach(function (x) {
                        x.checked = rs.indexOf(x.value) >= 0;
                    });
                    skillHint.textContent = self._skillOverrideHint(node);
                    self.queueAutoSave();
                });
                var clearSkills = el('button', 'af-import-btn', '清空=角色默认');
                clearSkills.type = 'button';
                clearSkills.addEventListener('click', function (e) {
                    e.stopPropagation();
                    node.skill_codes = [];
                    skillBox.querySelectorAll('input[type=checkbox]').forEach(function (x) { x.checked = false; });
                    skillHint.textContent = self._skillOverrideHint(node);
                    self.queueAutoSave();
                });
                [fromRole, clearSkills].forEach(function (b) {
                    b.addEventListener('click', function (e) { e.stopPropagation(); });
                    b.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
                    skillBtns.appendChild(b);
                });
                skillField.appendChild(skillBtns);
            }
            card.appendChild(skillField);
        }

        legend('执行');
        // 节点执行模型：留空 = 角色默认模型；FlowRunner 按 node.model_code 覆盖
        if (node.node_type !== 'flow') {
            // 节点智能体：留空 = 通用（跟随角色 agent_code/引擎）；选任务型 Agent 时
            // FlowRunner/派单以该 agent_code 委托执行（Weline_Ai 目录）
            var agentField = el('div', 'af-field');
            agentField.appendChild(el('label', null, '智能体'));
            var asel = document.createElement('select');
            var adef = document.createElement('option');
            adef.value = ''; adef.textContent = '— 通用（跟随角色）—';
            asel.appendChild(adef);
            (this.agents || []).forEach(function (a) {
                var opt = document.createElement('option');
                opt.value = a.code;
                opt.textContent = (a.name || a.code) + (a.code !== (a.name || a.code) ? '（' + a.code + '）' : '');
                if (a.description) opt.title = a.description;
                asel.appendChild(opt);
            });
            asel.value = node.agent_code || '';
            asel.addEventListener('change', function () {
                node.agent_code = asel.value || '';
            });
            asel.addEventListener('click', function (e) { e.stopPropagation(); });
            agentField.appendChild(asel);
            card.appendChild(agentField);

            var modelField = el('div', 'af-field');
            modelField.appendChild(el('label', null, '执行模型'));
            var msel = document.createElement('select');
            var mdef = document.createElement('option');
            mdef.value = ''; mdef.textContent = '— 角色默认模型 —';
            msel.appendChild(mdef);
            (this.models || []).forEach(function (m) {
                var opt = document.createElement('option');
                opt.value = m.code;
                opt.textContent = (m.name || m.code) + (m.supplier ? ' · ' + m.supplier : '');
                msel.appendChild(opt);
            });
            msel.value = node.model_code || '';
            msel.addEventListener('change', function () {
                node.model_code = msel.value || '';
            });
            msel.addEventListener('click', function (e) { e.stopPropagation(); });
            modelField.appendChild(msel);
            // 模型树形选择器：回写 msel.value + 派发 change，上方监听自动同步 node.model_code
            // 注意：必须在 msel 挂入 DOM 后 attach（Picker 要求 select 已有 parentNode）
            if (window.WelineModelPicker) {
                try {
                    var mselPicker = WelineModelPicker.attach(msel, {
                        models: this.models || [],
                        placeholder: '选择模型',
                        emptyOption: { value: '', label: '— 角色默认模型 —' },
                    });
                    if (!this._wmpPickers) this._wmpPickers = [];
                    this._wmpPickers.push(mselPicker);
                    card._wmpDestroy = function () { try { mselPicker.destroy(); } catch (e) {} };
                } catch (wmpErr) {
                    // 降级：保留原生 select，并把错误暴露到界面便于诊断
                    var wr = msel.previousElementSibling;
                    if (wr && wr.classList && wr.classList.contains('wmp-root')) wr.remove();
                    msel.style.cssText = '';
                    msel.classList.remove('wmp-src-hidden');
                    msel.tabIndex = 0;
                    modelField.appendChild(el('div', 'af-node-hint', 'picker: ' + (wmpErr && wmpErr.message)));
                }
            }
            card.appendChild(modelField);
        }

        var promptField = el('div', 'af-field');
        promptField.appendChild(el('label', null, '系统提示词覆盖'));
        var ta = document.createElement('textarea');
        ta.placeholder = '留空则使用角色默认提示词';
        ta.value = node.prompt_override || '';
        ta.addEventListener('input', function () { node.prompt_override = ta.value; });
        ta.addEventListener('click', function (e) { e.stopPropagation(); });
        ta.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
        promptField.appendChild(ta);

        var sub = el('div', 'af-node-sub');
        var imp = el('button', 'af-import-btn', '从角色导入');
        imp.type = 'button';
        imp.addEventListener('click', function (e) {
            e.stopPropagation();
            var p = self.rolePrompt(node.role_id);
            ta.value = p;
            node.prompt_override = p;
            self.queueAutoSave();
        });
        sub.appendChild(imp);
        // @资料选择器：从资料管理中选择，插入 @资料:material_key（避免手敲）。
        var matBtn = el('button', 'af-import-btn', '@资料');
        matBtn.type = 'button';
        matBtn.title = '选择组织/项目资料并插入引用；被引用资料只读';
        var matSelect = document.createElement('select');
        matSelect.style.maxWidth = '180px';
        matSelect.className = 'af-node-model-select';
        var matLoading = el('option', '', '加载资料…');
        matLoading.value = '';
        matSelect.appendChild(matLoading);
        apiGet('/agent/api/v1/material/list?project_id=' + encodeURIComponent(self.projectId || 0)).then(function (res) {
            matSelect.innerHTML = '';
            var empty = el('option', '', '选择资料…');
            empty.value = '';
            matSelect.appendChild(empty);
            var list = res && res.data && res.data.list ? res.data.list : [];
            list.forEach(function (m) {
                var opt = el('option', '', (parseInt(m.project_id, 10) === 0 ? '组织·' : '项目·') + (m.title || m.material_key));
                opt.value = m.material_key;
                matSelect.appendChild(opt);
            });
        }).catch(function () {
            matSelect.innerHTML = '';
            var err = el('option', '', '资料加载失败');
            err.value = '';
            matSelect.appendChild(err);
        });
        matBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            var key = matSelect.value || '';
            if (!key) { notify('请先选择资料'); return; }
            var insert = '@资料:' + key;
            ta.value = ta.value ? (ta.value.replace(/\s+$/, '') + '\n' + insert) : insert;
            node.prompt_override = ta.value;
            self.queueAutoSave();
        });
        [matSelect, matBtn].forEach(function (n) {
            n.addEventListener('click', function (e) { e.stopPropagation(); });
            n.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
        });
        sub.appendChild(matSelect);
        sub.appendChild(matBtn);
        sub.appendChild(el('span', 'af-node-hint', '留空=角色默认'));
        promptField.appendChild(sub);
        // 子流程节点没有角色提示词语义，不展示该区块
        if (node.node_type !== 'flow') {
            card.appendChild(promptField);
        }

        // 输出契约：规定本节点产出格式，作为下游节点输入上下文
        var contractField = el('div', 'af-field');
        contractField.appendChild(el('label', null, '输出契约（产出什么 → 下游输入）'));
        var contractTa = document.createElement('textarea');
        contractTa.placeholder = '留空 = 默认契约（交付物/摘要/数据/状态/交接背景）。例：输出 JSON {title, body_md, url}';
        contractTa.value = node.output_contract || '';
        contractTa.addEventListener('input', function () { node.output_contract = contractTa.value; });
        contractTa.addEventListener('click', function (e) { e.stopPropagation(); });
        contractTa.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
        contractField.appendChild(contractTa);
        card.appendChild(contractField);

        legend('运行策略');
        var intervalField = el('div', 'af-field');
        intervalField.appendChild(el('label', null, '巡检间隔（分钟；留空=自动30分钟，0=不巡检）'));
        var intervalInput = document.createElement('input');
        intervalInput.type = 'number';
        intervalInput.min = '0';
        intervalInput.step = '1';
        intervalInput.placeholder = '自动';
        intervalInput.value = (node.inspect_interval === null || node.inspect_interval === undefined)
            ? '' : Math.round(node.inspect_interval / 60);
        intervalInput.addEventListener('input', function () {
            var raw = (intervalInput.value || '').trim();
            if (raw === '') {
                // 留空 = 自动（系统默认节奏），与显式 0（不巡检）严格区分
                node.inspect_interval = null;
                return;
            }
            var m = parseInt(raw, 10);
            node.inspect_interval = isNaN(m) || m < 0 ? 0 : Math.min(43200, m) * 60;
        });
        intervalInput.addEventListener('click', function (e) { e.stopPropagation(); });
        intervalInput.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
        intervalField.appendChild(intervalInput);
        card.appendChild(intervalField);

        // 迭代预算：单回合工具循环轮数上限（生产型节点 ffmpeg 合成等刚需 20+，
        // 耗尽后系统自动沿会话续跑 2 次，等效预算 ×3）
        var iterField = el('div', 'af-field');
        iterField.appendChild(el('label', null, '迭代预算（轮；留空=默认30，上限50）'));
        var iterInput = document.createElement('input');
        iterInput.type = 'number';
        iterInput.min = '1';
        iterInput.max = '50';
        iterInput.step = '1';
        iterInput.placeholder = '30';
        iterInput.value = node.max_iterations ? node.max_iterations : '';
        iterInput.addEventListener('input', function () {
            var raw = (iterInput.value || '').trim();
            if (raw === '') {
                node.max_iterations = null;
                return;
            }
            var v = parseInt(raw, 10);
            node.max_iterations = isNaN(v) || v < 1 ? null : Math.min(50, v);
        });
        iterInput.addEventListener('click', function (e) { e.stopPropagation(); });
        iterInput.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
        iterField.appendChild(iterInput);
        card.appendChild(iterField);

        // 输入需求（REQ-启动智能化）：勾选后启动前系统会向用户收集 input_prompt 描述的信息
        var reqField = el('div', 'af-field');
        var reqLabel = el('label', 'af-req-check');
        var reqCb = document.createElement('input');
        reqCb.type = 'checkbox';
        reqCb.checked = !!node.requires_input;
        reqCb.addEventListener('click', function (e) { e.stopPropagation(); });
        reqCb.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
        reqLabel.appendChild(reqCb);
        reqLabel.appendChild(document.createTextNode(' 启动前需要用户提供信息'));
        reqField.appendChild(reqLabel);
        var reqTa = document.createElement('textarea');
        reqTa.className = 'af-req-prompt';
        reqTa.placeholder = '缺参时的询问引导语。例：请提供本次要制作的商品链接、风格要求和时长';
        reqTa.value = node.input_prompt || '';
        reqTa.style.display = node.requires_input ? '' : 'none';
        reqTa.addEventListener('input', function () { node.input_prompt = reqTa.value; });
        reqTa.addEventListener('click', function (e) { e.stopPropagation(); });
        reqTa.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
        reqCb.addEventListener('change', function () {
            node.requires_input = reqCb.checked ? 1 : 0;
            reqTa.style.display = reqCb.checked ? '' : 'none';
            self.queueAutoSave();
        });
        reqField.appendChild(reqTa);
        reqField.appendChild(el('div', 'af-node-hint',
            '通用型流程（每次运行对象不同）勾选：用户说「开始」时智能体会先询问收集，信息齐全才执行'));
        card.appendChild(reqField);

        legend('操作');
        var ops = el('div', 'af-node-ops');
        var up = el('button', null, '↑ 前移'); up.type = 'button';
        up.disabled = idx === 0;
        up.addEventListener('click', function (e) { e.stopPropagation(); self.moveNode(idx, -1); });
        var down = el('button', null, '↓ 后移'); down.type = 'button';
        down.disabled = idx === self.nodes.length - 1;
        down.addEventListener('click', function (e) { e.stopPropagation(); self.moveNode(idx, 1); });
        var del = el('button', 'af-node-del', '删除'); del.type = 'button';
        del.addEventListener('click', function (e) {
            e.stopPropagation();
            var label = (node.label || node.node_key || '该节点');
            afConfirm('删除节点「' + label + '」？删除后将自动保存。', function () {
                self._pushUndo();
                self.nodes.splice(idx, 1);
                self.renderCanvas();
                self.queueAutoSave(true);
            }, '删除节点');
        });
        ops.appendChild(up); ops.appendChild(down); ops.appendChild(del);
        card.appendChild(ops);

        /* ---- 节点 AI 操作：提示词优化 / 节点助手 / 角色对话 / 快捷派单 ---- */
        var aiOps = el('div', 'af-node-ai');
        var stop = function (e) { e.stopPropagation(); };

        // 节点助手：flow_builder 会话，scope=本节点+下游（需已保存流程）
        var assistBtn = el('button', 'af-ai-assist', '🧭 助手');
        assistBtn.type = 'button';
        assistBtn.title = '节点助手：可调整本节点及其下游节点';
        assistBtn.addEventListener('click', function (e) {
            stop(e);
            self.openNodeAssist(node);
        });
        aiOps.appendChild(assistBtn);

        if (node.node_type !== 'flow') {
            // 与节点角色直接对话（task 会话：角色本人 + 节点上下文注入）
            var chatBtn = el('button', null, '💬 对话');
            chatBtn.type = 'button';
            chatBtn.title = '与该节点绑定的角色助手聊天（多个智能体时可选择）';
            chatBtn.addEventListener('click', function (e) {
                stop(e);
                self.openNodeChatPicker(node, e);
            });
            aiOps.appendChild(chatBtn);

            // 快捷派单：右侧抽屉输入需求，点击发送后作为 AgentTask 派给节点角色
            var taskBtn = el('button', null, '📋 派单');
            taskBtn.type = 'button';
            taskBtn.title = '在右侧抽屉输入需求，派单给节点角色';
            taskBtn.addEventListener('click', function (e) {
                stop(e);
                self.openNodeDispatch(node);
            });
            aiOps.appendChild(taskBtn);

            // 提示词 AI 优化（prompt_override 为空时以角色默认提示词为基线）
            var optBtn = el('button', 'af-ai-opt', '✨ 优化');
            optBtn.type = 'button';
            optBtn.title = '在右侧抽屉输入优化要求，AI 改写本节点提示词';
            optBtn.addEventListener('click', function (e) {
                stop(e);
                self.openNodeOptimize(node);
            });
            aiOps.appendChild(optBtn);
        }
        card.appendChild(aiOps);
    };

    /* ---------- 节点 AI 操作 ---------- */

    /* 节点 AI 功能前置：先冲刷画布自动保存（新节点已落库为「空节点」），
       再确认 flowId 有效且画布干净后回调。 */
    FlowApp.prototype.requireSavedFlow = function (cb) {
        var self = this;
        this.flushAutoSave().then(function () {
            if (self.flowId > 0 && !self.isDirty()) { cb(); return; }
            notify(self.flowId > 0
                ? '画布保存失败，请重试后再使用节点 AI 功能'
                : '请先保存流程，再使用节点 AI 功能');
        });
    };

    FlowApp.prototype.openNodeAssist = function (node) {
        var self = this;
        // UI 反馈与保存解耦（UC-B3 root cause fix）：setChatMode/paintChatBoundNode 立即反馈，
        // 不等保存。requireSavedFlow 仅决定是否能 openCanvasChat 建服务端会话。
        // 原实现把 UI 反馈放在 requireSavedFlow 回调内——若 flushAutoSave 阻塞/alert 失败，UI 永无反馈。
        self.chat.nodeKey = node.node_key;
        self.chat.nodeLabel = self.nodeTitle(node, self.nodes.indexOf(node));
        self.setChatMode('assist');
        self.paintChatBoundNode();
        this.requireSavedFlow(function () {
            self.openCanvasChat('assist', node.node_key, {});
        });
    };

    FlowApp.prototype.openNodeTaskChat = function (node, agentCode, agentLabel) {
        if (!node.role_id) { notify('节点未绑定角色'); return; }
        var self = this;
        // 同 openNodeAssist：UI 反馈立即，保存解耦（UC-B4 root cause fix）
        self.chat.nodeKey = node.node_key;
        self.chat.nodeLabel = self.nodeTitle(node, self.nodes.indexOf(node));
        self.setChatMode('task');
        self.paintChatBoundNode();
        this.requireSavedFlow(function () {
            self.openCanvasChat('task', node.node_key, {
                agentCode: agentCode || node.agent_code || '',
                agentLabel: agentLabel || '',
            });
        });
    };

    /* 节点对话入口：先查该角色可对话智能体实例，>1 弹出选择菜单 */
    FlowApp.prototype.openNodeChatPicker = function (node, evt) {
        if (!node.role_id) { notify('节点未绑定角色'); return; }
        var self = this;
        this.requireSavedFlow(function () {
            apiGet(API + '/node-agents?flow_id=' + self.flowId + '&node_key=' + encodeURIComponent(node.node_key))
                .then(function (res) {
                    if (!res || !res.success || !res.data) {
                        // 端点异常不阻塞对话：退回无 pin 直接开
                        self.openNodeTaskChat(node, '', '');
                        return;
                    }
                    var d = res.data;
                    var agents = d.agents || [];
                    if (agents.length <= 1) {
                        var only = agents.length === 1 ? agents[0] : null;
                        self.openNodeTaskChat(node, only ? only.code : '', only ? only.label : '');
                        return;
                    }
                    self.showAgentPicker(agents, d.node_agent_code || '', evt, function (a) {
                        self.openNodeTaskChat(node, a.code, a.label);
                    });
                })
                .catch(function () { self.openNodeTaskChat(node, '', ''); });
        });
    };

    /* 智能体选择小菜单：定位在点击处，点外关闭 */
    FlowApp.prototype.showAgentPicker = function (agents, preselectCode, evt, cb) {
        var old = document.querySelector('.af-agent-picker');
        if (old) old.remove();
        var box = el('div', 'af-agent-picker');
        box.appendChild(el('div', 'af-agent-picker-title', '选择对话智能体'));
        agents.forEach(function (a) {
            var it = el('button', 'af-agent-picker-item' + (a.code === preselectCode ? ' is-sel' : ''),
                (a.is_leader ? '👑 ' : '🤖 ') + (a.label || a.code));
            it.type = 'button';
            if (a.is_leader) it.title = '角色牵头智能体（默认）';
            it.addEventListener('click', function (e) {
                e.stopPropagation();
                box.remove();
                cb(a);
            });
            box.appendChild(it);
        });
        document.body.appendChild(box);
        var x = evt && evt.clientX ? evt.clientX : window.innerWidth / 2;
        var y = evt && evt.clientY ? evt.clientY : window.innerHeight / 3;
        box.style.left = Math.max(8, Math.min(x - 40, window.innerWidth - 250)) + 'px';
        box.style.top = Math.max(8, y + 6) + 'px';
        setTimeout(function () {
            document.addEventListener('click', function h() {
                box.remove();
                document.removeEventListener('click', h);
            });
        }, 0);
    };

    /**
     * 节点动作抽屉：派单/优化提示词共用右侧会话面板，但不建服务端会话——
     * sessionId=0，sendChat 按 mode 分流到一次性动作接口，结果以消息形式回显。
     * 同时显式 setChatMode 触发 paintChatTabs → 一次性 alert 行填充文本 + data-m 属性（UC-B7/B8 修复）。
     */
    FlowApp.prototype.openNodeActionChat = function (mode, node) {
        var label = this.nodeTitle(node, this.nodes.indexOf(node));
        this.chat.sessionId = 0;
        this.chat.mode = mode;
        this.chat.nodeKey = node.node_key;
        this.chat.nodeLabel = label;
        this.chat.flowId = this.flowId;
        this.chat.busy = false;
        this.chat.autoModelCode = '';
        this.chat.modelCode = '';
        if (this.$chatMsgs) this.$chatMsgs.innerHTML = '';
        this.openChat();
        // 显式触发 mode 同步 → paintChatTabs 填充 .af-chat-once 文本 + data-m 属性
        // （openChat 内部也调 paintChatTabs，但时序上 chat.mode 在 openChat 前已赋值；
        //   这里再显式调一次保险——尤其 setChatMode 是 mode 状态机统一入口）
        this.setChatMode(mode);
        this.paintChatBoundNode();
        this.addChatMsg('system', mode === 'dispatch'
            ? '向「' + label + '」下达任务：输入需求后点击发送派单（作为 AgentTask 执行）'
            : '优化「' + label + '」的提示词：输入优化要求后点击发送；留空发送 = 全面优化');
    };

    FlowApp.prototype.openNodeDispatch = function (node) {
        if (!node.role_id) { notify('节点未绑定角色'); return; }
        // UI 反馈与保存解耦：openNodeActionChat 立即反馈 once alert 行 + mode 高亮，
        // 不等保存。requireSavedFlow 在 openNodeActionChat 内仍决定是否真的可以发消息。
        // 原实现把 openNodeActionChat 放在 requireSavedFlow 回调内——保存阻塞时 once alert 行永不出现（UC-B7 root cause）。
        this.openNodeActionChat('dispatch', node);
    };

    FlowApp.prototype.openNodeOptimize = function (node) {
        // 同 openNodeDispatch：UI 反馈立即，保存解耦（UC-B8 root cause fix）
        this.openNodeActionChat('optimize', node);
    }

    FlowApp.prototype.sendNodeDispatch = function (text) {
        var self = this;
        this.chat.busy = true;
        if (this.$chatSend) this.$chatSend.disabled = true;
        var title = this.chat.nodeLabel || this.chat.nodeKey;
        apiPost(API + '/node-task', {
            flow_id: this.chat.flowId || this.flowId,
            node_key: this.chat.nodeKey,
            prompt: text,
        }, { timeoutMs: 60000 }).then(function (res) {
            self.chat.busy = false;
            if (self.$chatSend) self.$chatSend.disabled = false;
            var msg = (res && res.msg) || (res && res.success ? '任务已下达' : '派单失败');
            self.addChatMsg(res && res.success ? 'assistant' : 'system', '【' + title + '】' + msg);
            self.showLog();
            self.logLine('【节点派单】' + title + '：' + msg,
                res && res.success ? 'info' : 'err');
            self.$log.scrollTop = self.$log.scrollHeight;
        }).catch(function (err) {
            self.chat.busy = false;
            if (self.$chatSend) self.$chatSend.disabled = false;
            self.addChatMsg('system', err && err.name === 'AbortError'
                ? '派单超时（60 秒无响应），请检查服务后重试'
                : '派单请求失败，请重试');
        });
    };

    FlowApp.prototype.sendNodeOptimize = function (text) {
        var self = this;
        this.chat.busy = true;
        if (this.$chatSend) this.$chatSend.disabled = true;
        var payload = {
            flow_id: this.chat.flowId || this.flowId,
            node_key: this.chat.nodeKey,
            instruction: text,
        };
        if (this.chat.modelCode) payload.model_code = this.chat.modelCode;
        // pending 反馈：LLM 优化实测 17-90s，无指示用户会以为卡死
        var pendingEl = el('div', 'af-chat-msg system', '⏳ 正在优化提示词（AI 生成约需 20~90 秒）…');
        if (this.$chatMsgs) {
            this.$chatMsgs.appendChild(pendingEl);
            this.$chatMsgs.scrollTop = this.$chatMsgs.scrollHeight;
        }
        var dropPending = function () { if (pendingEl.parentNode) pendingEl.parentNode.removeChild(pendingEl); };
        apiPost(API + '/node-optimize', payload, { timeoutMs: 180000 }).then(function (res) {
            dropPending();
            self.chat.busy = false;
            if (self.$chatSend) self.$chatSend.disabled = false;
            if (res && res.success && res.data && res.data.optimized_prompt) {
                var optimized = res.data.optimized_prompt;
                var node = null;
                self.nodes.forEach(function (n) {
                    if (n.node_key === self.chat.nodeKey) node = n;
                });
                if (node) {
                    node.prompt_override = optimized;
                    self.queueAutoSave();
                }
                // 回填可见编辑框（节点可能已折叠/重渲染，按 data-key 重新定位）
                var card = document.querySelector('.af-nodebox[data-key="' + self.chat.nodeKey + '"]');
                var pta = card ? card.querySelector('.af-field textarea') : null;
                if (pta) pta.value = optimized;
                self.addChatMsg('assistant', optimized);
                self.showLog();
                self.logLine('【提示词已优化】' + (self.chat.nodeLabel || self.chat.nodeKey) +
                    '（已回填编辑框，保存流程后生效）', 'ok');
            } else {
                self.addChatMsg('system', (res && res.msg) || 'AI 优化失败');
            }
        }).catch(function (err) {
            dropPending();
            self.chat.busy = false;
            if (self.$chatSend) self.$chatSend.disabled = false;
            self.addChatMsg('system', err && err.name === 'AbortError'
                ? '优化超时（180 秒无响应）——上游模型可能繁忙，请稍后重试'
                : '优化请求失败，请重试');
        });
    };

    FlowApp.prototype.nodeTitle = function (node, idx) {
        var label = (node.label || '').trim();
        // 兼容旧数据：自动生成的「节点N」不算命名，回退角色名/子流程名
        if (label && !/^节点\s*\d+$/.test(label)) return label;
        if (node.node_type === 'flow') {
            return node.flow_id ? ('子流程：' + this.flowName(node.flow_id)) : '未配置子流程';
        }
        if (node.role_id) return this.roleName(node.role_id).split(' (')[0];
        return '未配置节点 ' + (idx + 1);
    };

    FlowApp.prototype.refreshNodeTitle = function (node) {
        var idx = this.nodes.indexOf(node);
        var card = document.querySelector('.af-nodebox[data-key="' + node.node_key + '"]');
        if (card && idx >= 0) {
            // 标题含 #n 序号灰字前缀（af-nodebox-idx-inline），只重写正文 span 保序号
            var titleText = card.querySelector('.af-nodebox-title-text');
            if (titleText) titleText.textContent = this.nodeTitle(node, idx);
        }
    };

    /* ---------- 拖拽 ---------- */

    FlowApp.prototype.bindNodeDrag = function (card, node) {
        var self = this;
        var startX = 0, startY = 0, origX = 0, origY = 0, dragging = false, moved = false;

        var onMove = function (e) {
            if (!dragging) return;
            // 屏幕像素位移 → 世界坐标位移：除回 CSS zoom
            var z = self.zoom || 1;
            var dx = (e.clientX - startX) / z, dy = (e.clientY - startY) / z;
            if (!moved && Math.abs(dx) + Math.abs(dy) < 5) return;
            moved = true;
            node.x = Math.max(0, origX + dx);
            node.y = Math.max(0, origY + dy);
            card.style.left = node.x + 'px';
            card.style.top = node.y + 'px';
            self.drawEdges();
            self.growWorld(node);
        };
        var onEnd = function (e) {
            if (!dragging) return;
            dragging = false;
            card.classList.remove('is-dragging');
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', onEnd);
            window.removeEventListener('pointercancel', onEnd);
            try { card.releasePointerCapture(e.pointerId); } catch (err) {}
            if (!moved) {
                // 视为点击。R356 失败直达修正：卡面错误行文案承诺「点击卡片查看异常详情」，
                // 此前非卡头区点击（错误行/卡身空白）只会折叠展开——承诺落空，用户
                // 反复点击错误文字却只看到卡片开合。点击语义统一为「打开该节点会话/档案」：
                // 角色节点开实时会话（openNodeLive 内含 R354 失败会话直达 + 错误头卡），
                // 子流程节点开观察档案。展开/收起由卡头双击与 caret 单击承担。
                self._dragPreNodes = null;
                if (node.node_type !== 'flow') {
                    self.openNodeLive(node.node_key);
                } else {
                    self.openNodeInspect(node.node_key);
                }
            } else {
                // 拖拽前快照在 pointerdown 时抓取（此时坐标尚未变），undo 才能还原位置
                self._pushUndo(self._dragPreNodes || undefined);
                self._dragPreNodes = null;
                self.queueAutoSave(true); // 坐标变更落库
            }
        };
        card.addEventListener('pointerdown', function (e) {
            if (e.button !== 0) return;
            // 表单控件不触发拖拽/折叠；卡头中央 trigger 区由 click 事件单独处理（单击开抽屉/双击展开）
            if (e.target.closest('select,textarea,input,button,.af-field,.af-node-ops,.af-nodebox-head-trigger,.af-nodebox-caret,.af-nodebox-badge,.af-nodebox-hovops')) return;
            startX = e.clientX; startY = e.clientY;
            origX = node.x || 0; origY = node.y || 0;
            self._dragPreNodes = JSON.stringify(self.nodes); // 拖拽前快照，供 undo 还原
            dragging = true; moved = false;
            card.classList.add('is-dragging');
            try { card.setPointerCapture(e.pointerId); } catch (err) {}
            // window 级监听兜底（合成事件/pointer capture 失效时仍可拖）
            window.addEventListener('pointermove', onMove);
            window.addEventListener('pointerup', onEnd);
            window.addEventListener('pointercancel', onEnd);
            e.preventDefault();
        });
        card.addEventListener('pointermove', onMove);
        card.addEventListener('pointerup', onEnd);
        card.addEventListener('pointercancel', onEnd);
    };

    FlowApp.prototype.growWorld = function (node) {
        // 拖出边界时扩世界
        var needW = (node.x || 0) + NODE_W + 160 + WORLD_PAD;
        var needH = (node.y || 0) + 320 + WORLD_PAD;
        var curW = parseFloat(this.$world.style.width) || 0;
        var curH = parseFloat(this.$world.style.height) || 0;
        if (needW > curW || needH > curH) {
            this.sizeWorld(Math.max(curW, needW), Math.max(curH, needH));
        }
    };

    /* ---------- 画布缩放（CSS zoom 作用于 .af-world：坐标不变，视觉缩放） ---------- */

    FlowApp.prototype.setZoom = function (z) {
        z = parseFloat(z) || 1;
        z = Math.max(0.3, Math.min(2.5, z));
        if (Math.abs(z - this.zoom) < 0.001) { this.paintZoom(); return; }
        this.zoom = Math.round(z * 100) / 100;
        this.applyZoom();
        this._hasSavedZoom = true;
        try { window.localStorage.setItem('afZoom', String(this.zoom)); } catch (e) {}
    };

    /* BUG-309：窄屏 fit-to-nodes——默认桌面坐标（x219+）在 390 视口完全不可见，
       用户不知道要拖动画布找节点（实证：节点头带与 run-dock 几何重叠被抢占）。
       仅当无用户缩放偏好且视口 ≤640 时启动：把全部节点缩放进 stage 可见宽，
       并滚动到内容中心。用户一旦手动缩放（zoom 按钮/滚轮）本逻辑永久让位。 */
    FlowApp.prototype.fitToNodesIfNarrow = function () {
        if (this._hasSavedZoom) return;
        if (!this.$stage || !this.nodes || !this.nodes.length) return;
        var sw = this.$stage.clientWidth;
        if (!sw || sw > 640) return;
        var minX = Infinity, maxX = 0, minY = Infinity, maxY = 0;
        this.nodes.forEach(function (n) {
            minX = Math.min(minX, n.x || 0);
            maxX = Math.max(maxX, (n.x || 0) + NODE_W);
            minY = Math.min(minY, n.y || 0);
            maxY = Math.max(maxY, (n.y || 0) + 120);
        });
        var spanW = Math.max(maxX - minX, NODE_W);
        // 目标：节点群宽度适配 stage 可视宽（留 5% 边距），下限 0.45 保可读
        var fit = Math.min(1, (sw * 0.92) / spanW);
        fit = Math.max(0.45, Math.round(fit * 100) / 100);
        if (Math.abs(fit - this.zoom) > 0.01) {
            this.zoom = fit;
            this.applyZoom();
        }
        // 滚动到节点群左上（缩放后屏幕坐标 = 世界坐标 × zoom）
        try {
            this.$stage.scrollLeft = Math.max(0, minX * this.zoom - sw * 0.04);
            this.$stage.scrollTop = Math.max(0, minY * this.zoom - 24);
        } catch (e) {}
    };

    FlowApp.prototype.applyZoom = function () {
        if (this.$world) this.$world.style.zoom = String(this.zoom);
        this.paintZoom();
        // zoom 影响布局尺寸，连线坐标系不变但容器宽度变了——重画保持精确
        this.drawEdges();
    };

    FlowApp.prototype.paintZoom = function () {
        if (this.$zoomReset) this.$zoomReset.textContent = Math.round(this.zoom * 100) + '%';
    };

    /* ---------- 全屏编排模式：隐藏左栏/管理列表，画布占满（右侧仍是智能体面板） ---------- */

    FlowApp.prototype.setFocusMode = function (on) {
        on = !!on;
        var self = this;
        this._focusMode = on;
        var app = document.getElementById('agentFlowApp') || this.$app;
        if (app) app.classList.toggle('af-focus', on);
        // 进入全屏：详情必须先回到 .af-main 原车位（它可能正寄生在管理列表行内，
        // 而全屏下整个管理列表 display:none——不搬回会连画布一起被隐藏）
        if (on) {
            if (this._detailHomeParent && this.$detail && this.$detail.parentNode !== this._detailHomeParent) {
                this._detailHomeParent.insertBefore(this.$detail, this._detailHomeNext);
            }
            if (this.$detail) this.$detail.classList.remove('af-detail-inline');
            // 运行面板默认收起为胶囊（画布最大化）
            this.setRunPanelOpen(false);
            // 原生全屏：浏览器级沉浸（系统 UI 隐藏）；失败静默降级为 CSS 全屏
            try {
                if (document.documentElement.requestFullscreen && !document.fullscreenElement) {
                    this._nativeFs = true;
                    var p = document.documentElement.requestFullscreen();
                    if (p && p.catch) p.catch(function () { self._nativeFs = false; });
                }
            } catch (e) { this._nativeFs = false; }
        } else {
            // 退出全屏：恢复到行内寄生模式（被点记录正下方）
            this.mountDetailInline();
            // 还原运行面板（非全屏下它应常显）
            this.setRunPanelOpen(true);
            try {
                if (document.fullscreenElement && document.exitFullscreen) document.exitFullscreen();
            } catch (e) {}
            this._nativeFs = false;
        }
        if (this.$focusBtn) {
            this.$focusBtn.textContent = on ? '⛶ 退出全屏' : '⛶ 全屏编排';
            this.$focusBtn.title = on ? '退出全屏编排，回到列表+行内画布' : '全屏编排：隐藏左栏和列表，画布占满，专心编排';
        }
    };

    /* 运行面板开合（全屏/非全屏统一为浮动面板+右下胶囊） */
    FlowApp.prototype.setRunPanelOpen = function (open) {
        var panel = this.$runPanel || document.querySelector('#afRunPanel');
        var dock = this.$runDock || document.querySelector('#afRunDock');
        if (!panel) return;
        panel.classList.toggle('af-run-open', !!open);
        if (dock) dock.classList.toggle('af-hidden', !!open);
    };

    /* ---------- 通用分页条：‹ 1 2 3 … › ---------- */
    /**
     * opts: {total, page, pageSize, onPage(page)}
     * 返回 DOM 元素（total<=pageSize 时返回空 span，不显示）
     */
    FlowApp.prototype.renderPager = function (opts) {
        var total = Math.max(0, opts.total || 0);
        var pageSize = Math.max(1, opts.pageSize || 10);
        var pages = Math.max(1, Math.ceil(total / pageSize));
        var page = Math.max(1, Math.min(pages, opts.page || 1));
        var onPage = typeof opts.onPage === 'function' ? opts.onPage : function () {};
        var wrap = el('div', 'af-pager');
        if (total <= pageSize) return wrap;
        var mkBtn = function (text, targetPage, opts2) {
            opts2 = opts2 || {};
            var b = el('button', 'af-pager-btn' + (opts2.active ? ' active' : ''), text);
            b.type = 'button';
            b.disabled = !!opts2.disabled;
            b.dataset.page = String(targetPage);
            b.addEventListener('click', function (e) {
                e.stopPropagation();
                var p = parseInt(b.dataset.page, 10) || 1;
                if (p >= 1 && p <= pages && p !== page) onPage(p);
            });
            return b;
        };
        wrap.appendChild(mkBtn('‹', page - 1, { disabled: page <= 1 }));
        // 页码窗口：当前页 ±2，首尾各留 1
        var windowSize = 5;
        var start = Math.max(1, page - Math.floor(windowSize / 2));
        var end = Math.min(pages, start + windowSize - 1);
        start = Math.max(1, end - windowSize + 1);
        if (start > 1) {
            wrap.appendChild(mkBtn('1', 1, { active: page === 1 }));
            if (start > 2) wrap.appendChild(el('span', 'af-pager-ellipsis', '…'));
        }
        for (var p = start; p <= end; p++) {
            wrap.appendChild(mkBtn(String(p), p, { active: p === page }));
        }
        if (end < pages) {
            if (end < pages - 1) wrap.appendChild(el('span', 'af-pager-ellipsis', '…'));
            wrap.appendChild(mkBtn(String(pages), pages, { active: page === pages }));
        }
        wrap.appendChild(mkBtn('›', page + 1, { disabled: page >= pages }));
        return wrap;
    };

    /* ---------- 操作 ---------- */

    FlowApp.prototype.addNode = function () {
        this._pushUndo();
        var n = {
            node_key: 'node_' + Date.now().toString(36),
            node_type: 'role',
            role_id: 0,
            flow_id: 0,
            agent_code: '',
            prompt_override: '',
            model_code: '',
            skill_codes: [],
            label: '',
            // null=自动巡检（系统默认 30 分钟节奏）；用户显式填 0 才是不巡检
            inspect_interval: null,
            max_iterations: null,
            requires_input: 0,
            input_prompt: '',
            expanded: true, // 新节点直接展开便于配置
        };
        if (this.nodes.length) {
            var last = this.nodes[this.nodes.length - 1];
            n.x = (last.x || 0) + NODE_W + NODE_GAP_X;
            n.y = last.y || WORLD_PAD;
        } else {
            n.x = WORLD_PAD; n.y = WORLD_PAD;
        }
        this.nodes.push(n);
        this.renderCanvas();
        this.queueAutoSave(true); // 新节点立即落库为「空节点」，节点助手等可直接引用
        // BUG-38：长流程下新节点追加在最右端，落在画布视口外——用户点「+」零视觉反馈如同哑弹。
        // 滚入视口让新节点（展开态+角色选择器）立即可见可配。
        // 注意两连坑：scrollIntoView 在 CSS zoom 容器内计算失真（实测无效）；
        // 且同步赋值会被紧随的重排版（内容宽度变化/滚动锚定）吞掉——双 rAF 等布局尘埃落定再写
        if (this.$stage) {
            var selfAN = this;
            var nx = n.x || 0, ny = n.y || 0;
            requestAnimationFrame(function () {
                requestAnimationFrame(function () {
                    if (!selfAN.$stage) return;
                    var z = selfAN.zoom || 1;
                    selfAN.$stage.scrollLeft = Math.max(0, nx * z - selfAN.$stage.clientWidth / 2 + (NODE_W * z) / 2);
                    selfAN.$stage.scrollTop = Math.max(0, ny * z - selfAN.$stage.clientHeight / 3);
                });
            });
        }
    };

    FlowApp.prototype.moveNode = function (idx, dir) {
        var j = idx + dir;
        if (j < 0 || j >= this.nodes.length) return;
        this._pushUndo();
        var t = this.nodes[idx];
        this.nodes[idx] = this.nodes[j];
        this.nodes[j] = t;
        this.renderCanvas();
        this.queueAutoSave(true);
    };

    FlowApp.prototype.buildGraph = function () {
        var nodes = this.nodes.map(function (n, i) {
            return {
                node_key: n.node_key,
                node_type: n.node_type === 'flow' ? 'flow' : 'role',
                role_id: n.role_id,
                flow_id: n.flow_id || 0,
                agent_code: n.agent_code || '',
                model_code: n.model_code || '',
                prompt_override: n.prompt_override || '',
                output_contract: n.output_contract || '',
                skill_codes: Array.isArray(n.skill_codes) ? n.skill_codes : [],
                label: n.label || '',
                // 三态透传：null=自动（后端落 null 不落 0），0=显式不巡检
                inspect_interval: (n.inspect_interval === null || n.inspect_interval === undefined) ? null : n.inspect_interval,
                max_iterations: (n.max_iterations === null || n.max_iterations === undefined) ? null : n.max_iterations,
                requires_input: n.requires_input ? 1 : 0,
                input_prompt: n.input_prompt || '',
                x: Math.round(n.x || 0),
                y: Math.round(n.y || 0),
            };
        });
        var edges = [];
        for (var i = 0; i < nodes.length - 1; i++) {
            edges.push({ from_node_key: nodes[i].node_key, to_node_key: nodes[i + 1].node_key });
        }
        return { nodes: nodes, edges: edges };
    };

    FlowApp.prototype.save = function () {
        var self = this;
        var name = (this.$name.value || '').trim();
        if (!name) { notify('请填写流程名称'); return; }
        if (!this.nodes.length) { notify('请至少添加一个节点'); return; }
        for (var i = 0; i < this.nodes.length; i++) {
            var nd = this.nodes[i];
            if (nd.node_type === 'flow' ? !nd.flow_id : !nd.role_id) {
                notify('节点 ' + (i + 1) + (nd.node_type === 'flow' ? ' 未选择子流程' : ' 未选择角色'));
                return;
            }
        }
        apiPost(API + '/save', {
            flow_id: this.flowId || undefined,
            project_id: this.$project ? (parseInt(this.$project.value, 10) || 0) : 0,
            lead_role_id: this.$leadRole ? (parseInt(this.$leadRole.value, 10) || 0) : 0,
            name: name,
            description: this.$desc.value || '',
            status: this.$status.value || 'draft',
            graph: this.buildGraph(),
        }).then(function (res) {
            if (res && res.success && res.data) {
                self.flowId = res.data.flow_id;
                self.flowVersion = res.data.version;
                self.projectId = self.$project ? (parseInt(self.$project.value, 10) || 0) : 0;
                self.$meta.textContent = 'v' + res.data.version;
                self.renderStatusChip();
                self.savedSig = self.graphSig();
                self.savedMetaSig = self.metaSig();
                self.loadFlows();
                self.hideStaleBadge();
            } else {
                notify((res && res.msg) || '保存失败');
            }
        }).catch(notifyNetFail('保存'));
    };

    /* ---------- 体检 / AI 生成 ---------- */

    FlowApp.prototype.lintFlow = function () {
        var self = this;
        if (!this.nodes.length) { notify('画布为空，无需体检'); return; }
        // 两阶段（UX 验收修复）：结构体检秒回先渲染；AI 深度体检异步追加，
        // AI 挂死/超时不影响结构结果，失败降级为警告行而非无声消失。
        // 体检结果同时进 toast 摘要——运行面板折叠时用户也能看到结论
        var graphPayload = { graph: this.buildGraph(), flow_id: this.flowId || undefined };
        var structuralDone = false;
        var aiDone = false;
        var issueCount = 0;
        var toastSummary = function () {
            if (!structuralDone || !aiDone) return;
            // BUG-43：类型语义——通过=success（图标自带 ✓ 不手写）；有问题=info（体检本身成功执行，发现项是注意而非失败）
            if (issueCount === 0) {
                notify('流程体检完成：未发现结构/契约问题', 'success');
            } else {
                notify('流程体检完成：' + issueCount + ' 条问题（详见运行面板日志）', 'info');
            }
        };
        // BUG-44：体检日志写进收起态面板=写进看不见的地方（BUG-21 同病灶第二现场）——强制展开运行面板
        self.setRunPanelOpen(true);
        self.showLog();
        self.logLine('【流程体检】结构检查中…', '');
        // BUG-43：进行中中性消息显式 info——默认判型落 error 档语义错位（⚠ 红错图标配进行中文案）
        notify('流程体检中：结构检查秒回，AI 深度体检需约 30-120 秒…', 'info');
        apiPost(API + '/lint', Object.assign({ mode: 'structural' }, graphPayload))
            .then(function (res) {
                structuralDone = true;
                if (!res || !res.success || !res.data) {
                    self.logLine('【流程体检】结构检查失败：' + ((res && res.msg) || '接口异常'), 'err');
                    issueCount += 999;
                    toastSummary();
                    return;
                }
                var issues = res.data.issues || [];
                var errs = res.data.error_count || 0;
                var warns = res.data.warning_count || 0;
                issueCount += issues.length;
                if (!issues.length) {
                    self.logLine('【流程体检·结构】✓ 通过：未发现结构/连线问题', 'ok');
                } else {
                    self.logLine('【流程体检·结构】' + errs + ' 错误 / ' + warns + ' 警告', errs ? 'err' : 'warn');
                    issues.forEach(function (i) {
                        self.logLine('[' + i.level + '] ' + (i.message || ''), i.level === 'error' ? 'err' : 'warn');
                    });
                }
                toastSummary();
            })
            .catch(function () {
                structuralDone = true;
                self.logLine('【流程体检】结构检查请求失败/超时，请重试', 'err');
                issueCount += 999;
                toastSummary();
            });
        self.logLine('【流程体检】AI 深度体检中（较慢，结果稍后追加）…', '');
        apiPost(API + '/lint', Object.assign({ mode: 'ai' }, graphPayload), { timeoutMs: 120000 })
            .then(function (res) {
                aiDone = true;
                if (!res || !res.success || !res.data) {
                    self.logLine('【流程体检·AI】失败：' + ((res && res.msg) || '接口异常'), 'warn');
                    issueCount += 1;
                    toastSummary();
                    return;
                }
                if (res.data.ai_error) {
                    self.logLine('【流程体检·AI】' + res.data.ai_error, 'warn');
                    issueCount += 1;
                    toastSummary();
                    return;
                }
                var issues = res.data.issues || [];
                issueCount += issues.length;
                if (!issues.length) {
                    self.logLine('【流程体检·AI】✓ 未发现契约/衔接问题', 'ok');
                    toastSummary();
                    return;
                }
                self.logLine('【流程体检·AI】' + issues.length + ' 条建议', 'warn');
                issues.forEach(function (i) {
                    self.logLine('[ai-' + (i.level || 'warning') + '] ' + (i.message || ''), i.level === 'error' ? 'err' : 'warn');
                });
                toastSummary();
            })
            .catch(function () {
                aiDone = true;
                self.logLine('【流程体检·AI】请求失败/超时（结构结果不受影响）', 'warn');
                issueCount += 1;
                toastSummary();
            });
    };

    /* 「AI 生成」= 打开流程生成助手画布会话：助手直接在画布上建流程，
       用户在右侧会话里描述需求，画布随 flow.canvas 工具调用实时更新。 */
    FlowApp.prototype.aiGenerate = function () {
        var self = this;
        // 先冲刷自动保存：画布节点已落库则直接用该流程开助手；
        // 仍无 flowId 且有节点 = 保存失败，避免草稿流程覆盖本地节点
        this.flushAutoSave().then(function () {
            if (!self.flowId && self.nodes.length) {
                notify('画布有未保存的节点，请先「保存」再用 AI 助手编排');
                return;
            }
            self.openCanvasChat('build', '', {
                name: (self.$name.value || '').trim(),
                description: (self.$desc.value || '').trim(),
            });
        });
    };

    FlowApp.prototype.loadFlows = function () {
        var self = this;
        apiGet(API + '/flows').then(function (res) {
            if (res && res.success) {
                self.flows = (res.data && res.data.flows) || [];
                self.renderManage();
            } else {
                // UX 验收修复：接口业务失败不再无声空态
                self.renderManageError('流程列表加载失败' + ((res && res.msg) ? '：' + res.msg : ''));
            }
        }).catch(function () {
            // UX 验收修复：网络/服务异常（滚动重启 502 等）给明确错误态+重试，
            // 不再让页面永久空白、用户分不清是没数据还是坏了
            self.renderManageError('流程列表加载失败：网络或服务异常');
        });
    };

    /* 列表加载错误态：明示原因 + 重试按钮（替代原永久空白） */
    FlowApp.prototype.renderManageError = function (msg) {
        if (!this.$mgRows) return;
        var self = this;
        this.$mgRows.innerHTML = '';
        var box = el('div', 'af-mg-error');
        box.appendChild(el('div', 'af-mg-error-text', '⚠ ' + msg));
        var retry = el('button', 'af-mg-retry', '↻ 重试');
        retry.type = 'button';
        retry.addEventListener('click', function () { self.loadFlows(); });
        box.appendChild(retry);
        this.$mgRows.appendChild(box);
        var mc = document.getElementById('mgCount');
        if (mc) mc.textContent = '加载失败';
    };

    FlowApp.prototype.loadRuns = function () {
        var self = this;
        if (!this.flowId) { this.$runs.innerHTML = ''; this.$runs.style.display = 'none'; return; }
        apiGet(API + '/runs?flow_id=' + this.flowId).then(function (res) {
            if (!res || !res.success) return;
            var runs = (res.data && res.data.runs) || [];
            self.$runs.innerHTML = '';
            self.$runs.style.display = runs.length ? '' : 'none';
            // 运行 chips 分页：每页 8 条
            var runsPageSize = 8;
            var runsPages = Math.max(1, Math.ceil(runs.length / runsPageSize));
            var runsPage = Math.max(1, Math.min(runsPages, self._runsPage || 1));
            self._runsPage = runsPage;
            runs.slice((runsPage - 1) * runsPageSize, runsPage * runsPageSize).forEach(function (r) {
                var chip = el('span', 'af-run-chip', '');
                chip.dataset.runId = r.run_id;
                var dot = el('span', 'st-' + esc(r.status), '●');
                chip.appendChild(dot);
                chip.appendChild(document.createTextNode(
                    ' #' + r.run_id + ' ' + esc(fmtRunStatus(r.status)) + ' · ' +
                    new Date((r.created_time || 0) * 1000).toLocaleString() +
                    ' · ' + esc((r.input_text || '').slice(0, 30))));
                self.$runs.appendChild(chip);
            });
            self.$runs.appendChild(self.renderPager({
                total: runs.length,
                page: runsPage,
                pageSize: runsPageSize,
                onPage: function (p) { self._runsPage = p; self.loadRuns(); },
            }));
        });
    };

    FlowApp.prototype.onRunClick = function (e) {
        var chip = e.target.closest('.af-run-chip');
        if (!chip) return;
        this.showRunDetail(parseInt(chip.dataset.runId, 10) || 0);
    };

    /* 运行详情 → 底部日志面板（chip 点击与手风琴「详情」共用） */
    FlowApp.prototype.showRunDetail = function (runId) {
        var self = this;
        if (!runId) return;
        apiGet(API + '/run?id=' + runId).then(function (res) {
            if (!res || !res.success || !res.data) return;
            var run = res.data.run;
            // BUG-21（2026-11-28 实测立法）：详情按钮原先把日志写进 run 面板
            // 却不保证面板可见——胶囊收起态点击零视觉反馈=哑按钮。展开面板+
            // 滚入视野，用户点「详情」必须立刻看到东西。
            self.setRunPanelOpen(true);
            self.showLog('');
            self.logLine('运行 #' + run.run_id + ' · ' + fmtRunStatus(run.status), 'info');
            (run.node_runs || []).forEach(function (nr) {
                var cls = nr.status === 'done' ? 'ok' : (nr.status === 'failed' ? 'err' : 'warn');
                self.logLine('— ' + nr.node_key + ' [' + fmtRunStatus(nr.status) + '] ' + (nr.duration_ms || 0) + 'ms', cls);
                // BUG-21 同链：失败节点的错误文本必须直接可见——用户点详情
                // 的第一诉求就是「为什么挂」，不能只有状态字没有原因
                if (nr.error) self.logLine('  ✗ ' + String(nr.error).slice(0, 300), 'err');
                if (nr.output) self.logLine(nr.output.slice(0, 800), '');
            });
            if (run.result && run.result.error) {
                self.logLine('【失败原因】' + String(run.result.error).slice(0, 400), 'err');
            }
            if (run.result && run.result.output) {
                self.logLine('【最终输出】', 'info');
                self.logLine(run.result.output, '');
            }
            self.$log.scrollTop = self.$log.scrollHeight;
            if (self.$log.scrollIntoView) {
                self.$log.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
        });
    };

    /* ---------- 产物管理抽屉 ---------- */

    FlowApp.prototype.toggleDeliverables = function () {
        if (this.$del && this.$del.classList.contains('open')) {
            this.closeDeliverables();
        } else {
            this.openDeliverables();
        }
    };

    FlowApp.prototype.openDeliverables = function () {
        this.openDeliverablesFor(this.flowId);
    };

    /* fid 可为任意流程（统计行「产物 N」点击时不切画布，直接看该流程产物） */
    FlowApp.prototype.openDeliverablesFor = function (fid, focusDeliverableId) {
        fid = parseInt(fid, 10) || 0;
        if (fid <= 0) { notify('请先选择一个流程'); return; }
        if (this._delFlowId !== fid) {
            this._delPage = 1; this._delRunId = 0; this._delAutoLatest = true;
        }
        this._delFlowId = fid;
        this._delFocusId = parseInt(focusDeliverableId, 10) || 0;
        var f = null;
        (this.flows || []).forEach(function (x) { if (x.flow_id === fid) f = x; });
        if (this.$delTitle) this.$delTitle.textContent = '产物管理 · ' + (f ? (f.name || ('#' + fid)) : ('#' + fid));
        if (this.$del) this.$del.classList.add('open');
        this.loadDeliverables(fid);
    };

    FlowApp.prototype.closeDeliverables = function () {
        if (this.$del) this.$del.classList.remove('open');
    };

    /* ---------- 定时触发弹窗（人性化版） ----------
       运营视角设计（参考飞书/钉钉任务中心/Calendly）：
       - 频率用大白话选项：每天 / 每周指定几天 / 每隔几小时，cron 对用户不可见
       - 时间用 time picker，不用手填数字
       - 实时生成一句人话摘要 + 未来 3 次执行时间预览（所见即所得，防配错）
       - cron 原始表达式收进「高级」折叠区，双向同步，专家仍可手改 */

    /** cron(5段) → 结构化状态；无法识别的返回 custom */
    function parseCronState(expr) {
        var st = { mode: 'daily', hh: 8, mm: 30, intervalH: 6, weekdays: [1], raw: expr };
        var p = String(expr || '').trim().split(/\s+/);
        if (p.length !== 5) { st.mode = 'custom'; return st; }
        var mi = p[0], hh = p[1], dom = p[2], mon = p[3], dow = p[4];
        var miN = parseInt(mi, 10);
        if (!/^\d+$/.test(mi) || miN < 0 || miN > 59) { st.mode = 'custom'; return st; }
        st.mm = miN;
        if (dom === '*' && mon === '*' && dow === '*' && /^\d+$/.test(hh)) {
            var hhN = parseInt(hh, 10);
            if (hhN >= 0 && hhN <= 23) { st.mode = 'daily'; st.hh = hhN; return st; }
        }
        if (dom === '*' && mon === '*' && dow === '*' && /^\*\/(\d+)$/.test(hh)) {
            var iv = parseInt(hh.match(/^\*\/(\d+)$/)[1], 10);
            if (iv >= 1 && iv <= 23) { st.mode = 'interval'; st.intervalH = iv; return st; }
        }
        if (dom === '*' && mon === '*' && /^\d+$/.test(hh) && /^[\d,]+$/.test(dow)) {
            var days = dow.split(',').map(function (s) { return parseInt(s, 10); })
                .filter(function (d) { return d >= 0 && d <= 6; });
            if (days.length) {
                st.mode = 'weekly'; st.hh = parseInt(hh, 10); st.weekdays = days;
                return st;
            }
        }
        st.mode = 'custom';
        return st;
    }

    /** 结构化状态 → cron 5 段表达式；custom 模式原样返回 raw */
    function buildCron(st) {
        if (st.mode === 'custom') return (st.raw || '').trim();
        if (st.mode === 'interval') return st.mm + ' */' + st.intervalH + ' * * *';
        if (st.mode === 'weekly') {
            var days = (st.weekdays || []).slice().sort(function (a, b) { return a - b; });
            return st.mm + ' ' + st.hh + ' * * ' + days.join(',');
        }
        return st.mm + ' ' + st.hh + ' * * *';
    }

    var WEEKDAY_NAMES = ['日', '一', '二', '三', '四', '五', '六'];
    function pad2(n) { return (n < 10 ? '0' : '') + n; }

    /** 人话摘要：所见即所得防配错 */
    function cronSummaryText(st) {
        var time = pad2(st.hh) + ':' + pad2(st.mm);
        if (st.mode === 'custom') return '自定义 cron 表达式（高级模式）';
        if (st.mode === 'interval') {
            return '每隔 ' + st.intervalH + ' 小时自动运行一次（每小时第 ' + st.mm + ' 分钟）';
        }
        if (st.mode === 'weekly') {
            var days = (st.weekdays || []).slice().sort(function (a, b) { return a - b; });
            if (!days.length) return '请先至少勾选一个星期几';
            var names = days.map(function (d) { return '周' + WEEKDAY_NAMES[d]; }).join('、');
            return '每' + names + ' 的 ' + time + ' 自动运行';
        }
        return '每天早上 ' + time + ' 自动运行';
    }

    /** 逐分钟扫描计算未来 N 次执行时刻（本地时区）。cron 段支持 *、数字、逗号、步进 */
    function cronNextRuns(expr, count) {
        var parts = String(expr || '').trim().split(/\s+/);
        if (parts.length !== 5) return [];
        function matchField(spec, val, min, max) {
            if (spec === '*') return true;
            var ok = false;
            spec.split(',').forEach(function (piece) {
                if (ok) return;
                var stepM = piece.match(/^(.+)\/(\d+)$/);
                var base = piece, step = 1;
                if (stepM) { base = stepM[1]; step = parseInt(stepM[2], 10); }
                var lo = min, hi = max;
                if (base === '*') { /* full range */ }
                else if (/^\d+$/.test(base)) { lo = hi = parseInt(base, 10); }
                else if (/^(\d+)-(\d+)$/.test(base)) {
                    var rm = base.match(/^(\d+)-(\d+)$/);
                    lo = parseInt(rm[1], 10); hi = parseInt(rm[2], 10);
                } else return;
                if (val < lo || val > hi) return;
                if ((val - lo) % step === 0) ok = true;
            });
            return ok;
        }
        var out = [];
        var t = new Date();
        t.setSeconds(0, 0);
        t = new Date(t.getTime() + 60000);
        var guard = 0;
        while (out.length < count && guard < 366 * 24 * 60) {
            guard++;
            var mi = t.getMinutes(), hh = t.getHours(), dom = t.getDate(),
                mon = t.getMonth() + 1, dow = t.getDay();
            if (matchField(parts[0], mi, 0, 59) && matchField(parts[1], hh, 0, 23)
                && matchField(parts[2], dom, 1, 31) && matchField(parts[3], mon, 1, 12)
                && matchField(parts[4], dow, 0, 6)) {
                out.push(new Date(t.getTime()));
            }
            t = new Date(t.getTime() + 60000);
        }
        return out;
    }

    FlowApp.prototype.openScheduleDialog = function (fid, flowName) {
        var self = this;
        fid = parseInt(fid, 10) || 0;
        if (fid <= 0) return;
        var f = null;
        (this.flows || []).forEach(function (x) { if (parseInt(x.flow_id, 10) === fid) f = x; });
        var sched = (f && f.schedule) || null;
        var curCron = sched ? (sched.trigger_expr || '30 8 * * *') : '30 8 * * *';
        var curEnabled = sched ? (sched.status === 'enabled') : true;
        var st = parseCronState(curCron);

        var mask = el('div', 'af-modal-mask');
        var box = el('div', 'af-modal af-sched-modal');
        var head = el('div', 'af-modal-head');
        head.appendChild(el('span', 'af-modal-title', '⏰ 定时触发 · ' + (flowName || ('#' + fid))));
        var x = el('button', 'af-modal-x', '×');
        x.type = 'button';
        x.addEventListener('click', function () { mask.remove(); });
        head.appendChild(x);
        box.appendChild(head);

        var body = el('div', 'af-modal-body');
        body.appendChild(el('div', 'af-sched-hint',
            '到时间后，由流程第一个节点的角色自动执行这条流程。选好频率和时间就行，其余不用管。'));

        /* 频率 chips */
        var modeRow = el('div', 'af-sched-modes');
        var MODES = [
            { k: 'daily', t: '每天' },
            { k: 'weekly', t: '每周指定几天' },
            { k: 'interval', t: '每隔几小时' },
        ];
        var modeBtns = {};
        MODES.forEach(function (m) {
            var b = el('button', 'af-sched-mode', m.t);
            b.type = 'button';
            b.dataset.mode = m.k;
            b.addEventListener('click', function () {
                if (st.mode !== 'custom') { st.mode = m.k; sync(); }
                else { st = parseCronState(buildCron({ mode: m.k, hh: st.hh, mm: st.mm, intervalH: st.intervalH, weekdays: st.weekdays })); st.mode = m.k; sync(); }
            });
            modeBtns[m.k] = b;
            modeRow.appendChild(b);
        });
        body.appendChild(modeRow);

        /* 每周：星期选择 chips */
        var weekWrap = el('div', 'af-sched-week');
        weekWrap.appendChild(el('label', 'af-sched-label', '哪几天运行'));
        var weekChips = el('div', 'af-sched-weekchips');
        var weekEls = {};
        [1, 2, 3, 4, 5, 6, 0].forEach(function (d) {
            var c = el('button', 'af-sched-daychip', '周' + WEEKDAY_NAMES[d]);
            c.type = 'button';
            c.addEventListener('click', function () {
                var i = st.weekdays.indexOf(d);
                if (i >= 0) { if (st.weekdays.length > 1) st.weekdays.splice(i, 1); }
                else st.weekdays.push(d);
                sync();
            });
            weekEls[d] = c;
            weekChips.appendChild(c);
        });
        weekWrap.appendChild(weekChips);
        body.appendChild(weekWrap);

        /* 时间选择行：每天/每周用 time picker；间隔模式用小时数 stepper + 分钟 */
        var timeWrap = el('div', 'af-sched-time');
        var timeLabel = el('label', 'af-sched-label', '几点运行');
        var timeInput = document.createElement('input');
        timeInput.type = 'time';
        timeInput.className = 'af-sched-timeinput';
        timeInput.addEventListener('change', function () {
            var v = String(timeInput.value || '').split(':');
            if (v.length === 2) { st.hh = parseInt(v[0], 10) || 0; st.mm = parseInt(v[1], 10) || 0; sync(true); }
        });
        timeWrap.appendChild(timeLabel);
        timeWrap.appendChild(timeInput);
        body.appendChild(timeWrap);

        var ivWrap = el('div', 'af-sched-interval');
        ivWrap.appendChild(el('label', 'af-sched-label', '每隔几小时运行一次'));
        var ivRow = el('div', 'af-sched-ivrow');
        var ivInput = document.createElement('input');
        ivInput.type = 'number';
        ivInput.className = 'af-sched-ivinput';
        ivInput.min = '1'; ivInput.max = '23'; ivInput.step = '1';
        ivInput.addEventListener('change', function () {
            var v = parseInt(ivInput.value, 10);
            if (v >= 1 && v <= 23) { st.intervalH = v; sync(true); }
        });
        ivRow.appendChild(ivInput);
        ivRow.appendChild(el('span', 'af-sched-ivunit', '小时'));
        ivWrap.appendChild(ivRow);
        var ivMinRow = el('div', 'af-sched-ivrow');
        ivMinRow.appendChild(el('span', 'af-sched-ivunit', '在每小时的第'));
        var ivMinInput = document.createElement('input');
        ivMinInput.type = 'number';
        ivMinInput.className = 'af-sched-ivinput';
        ivMinInput.min = '0'; ivMinInput.max = '59';
        ivMinInput.addEventListener('change', function () {
            var v = parseInt(ivMinInput.value, 10);
            if (v >= 0 && v <= 59) { st.mm = v; sync(true); }
        });
        ivMinRow.appendChild(ivMinInput);
        ivMinRow.appendChild(el('span', 'af-sched-ivunit', '分钟触发'));
        ivWrap.appendChild(ivMinRow);
        body.appendChild(ivWrap);

        /* 人话摘要 + 未来 3 次预览 */
        var summary = el('div', 'af-sched-summary');
        body.appendChild(summary);
        var nextBox = el('div', 'af-sched-nexts');
        body.appendChild(nextBox);

        /* 启用开关 */
        var enableWrap = el('label', 'af-sched-enable');
        var enableChk = document.createElement('input');
        enableChk.type = 'checkbox';
        enableChk.checked = curEnabled;
        enableWrap.appendChild(enableChk);
        enableWrap.appendChild(el('span', null, '启用定时（不勾选则保存后暂停，随时可再开）'));
        body.appendChild(enableWrap);

        /* 高级：cron 原始表达式（双向同步） */
        var adv = document.createElement('details');
        adv.className = 'af-sched-adv';
        var advSum = document.createElement('summary');
        advSum.textContent = '高级：直接编辑 cron 表达式';
        adv.appendChild(advSum);
        var cronInput = el('input', 'af-sched-cron');
        cronInput.type = 'text';
        cronInput.placeholder = '30 8 * * *';
        cronInput.addEventListener('change', function () {
            var v = (cronInput.value || '').trim();
            if (v.split(/\s+/).length !== 5) {
                msg.textContent = 'cron 需 5 段（分 时 日 月 周），如 30 8 * * *';
                msg.style.color = 'var(--af-danger, #e06)';
                return;
            }
            st = parseCronState(v);
            st.raw = v;
            msg.textContent = '';
            sync();
        });
        adv.appendChild(cronInput);
        body.appendChild(adv);

        var msg = el('div', 'af-sched-msg');
        body.appendChild(msg);
        box.appendChild(body);

        /* 状态 → UI 同步（skipInputs 防输入中自我覆盖） */
        function sync(skipInputs) {
            Object.keys(modeBtns).forEach(function (k) {
                modeBtns[k].classList.toggle('active', st.mode === k);
                modeBtns[k].disabled = (st.mode === 'custom');
            });
            weekWrap.hidden = (st.mode !== 'weekly');
            timeWrap.hidden = (st.mode !== 'daily' && st.mode !== 'weekly');
            ivWrap.hidden = (st.mode !== 'interval');
            if (!skipInputs) {
                timeInput.value = pad2(st.hh) + ':' + pad2(st.mm);
                ivInput.value = String(st.intervalH);
                ivMinInput.value = String(st.mm);
                cronInput.value = buildCron(st);
            }
            Object.keys(weekEls).forEach(function (d) {
                weekEls[d].classList.toggle('active', st.weekdays.indexOf(parseInt(d, 10)) >= 0);
            });
            // 摘要 + 校验
            var err = '';
            if (st.mode === 'weekly' && !st.weekdays.length) err = '请先至少勾选一个星期几';
            if (st.mode === 'custom' && (st.raw || '').trim().split(/\s+/).length !== 5) err = 'cron 需 5 段（分 时 日 月 周）';
            summary.textContent = err ? err : cronSummaryText(st);
            summary.classList.toggle('err', !!err);
            // 未来 3 次预览
            nextBox.innerHTML = '';
            if (!err) {
                var runs = cronNextRuns(buildCron(st), 3);
                if (runs.length) {
                    nextBox.appendChild(el('div', 'af-sched-nextlabel', '接下来 3 次执行时间'));
                    runs.forEach(function (d) {
                        var wk = '周' + WEEKDAY_NAMES[d.getDay()];
                        nextBox.appendChild(el('div', 'af-sched-nextitem',
                            (d.getMonth() + 1) + '月' + d.getDate() + '日 ' + wk + ' ' + pad2(d.getHours()) + ':' + pad2(d.getMinutes())));
                    });
                }
            }
        }

        var foot = el('div', 'af-modal-foot');
        if (sched) {
            var delBtn = el('button', 'af-btn-danger', '删除定时');
            delBtn.type = 'button';
            delBtn.addEventListener('click', function () {
                // BUG-42：原生 confirm → agentConfirm 非阻塞弹层
                window.agentConfirm('确定删除该流程的定时任务？', function () {
                    apiPost(API + '/schedule', { flow_id: fid, action: 'delete' }).then(function (res) {
                        if (res && res.success) { notify('定时任务已删除', 'success'); mask.remove(); self.reloadFlows(); }
                        else notify((res && res.msg) || '删除失败');
                    });
                });
            });
            foot.appendChild(delBtn);
        }
        var cancel = el('button', '', '取消');
        cancel.type = 'button';
        cancel.addEventListener('click', function () { mask.remove(); });
        foot.appendChild(cancel);
        var save = el('button', 'op-primary', '保存定时');
        save.type = 'button';
        save.addEventListener('click', function () {
            var expr = buildCron(st);
            if (!expr || expr.split(/\s+/).length !== 5) {
                msg.textContent = '配置不完整：' + (st.mode === 'weekly' && !st.weekdays.length ? '请先勾选星期几' : 'cron 格式有误');
                msg.style.color = 'var(--af-danger, #e06)';
                return;
            }
            save.disabled = true;
            apiPost(API + '/schedule', {
                flow_id: fid, cron_expr: expr, enabled: enableChk.checked ? 1 : 0,
            }).then(function (res) {
                save.disabled = false;
                if (res && res.success) {
                    notify('定时触发已保存' + (enableChk.checked ? '（已启用）' : '（已暂停）'), 'success');
                    mask.remove();
                    self.reloadFlows();
                } else {
                    msg.textContent = (res && res.msg) || '保存失败';
                    msg.style.color = 'var(--af-danger, #e06)';
                }
            }).catch(function () { save.disabled = false; msg.textContent = '网络错误'; });
        });
        foot.appendChild(save);
        box.appendChild(foot);

        mask.appendChild(box);
        document.body.appendChild(mask);
        sync();
    };

    /* 重新拉取流程列表（保存定时后刷新 ⏰ 徽标） */
    FlowApp.prototype.reloadFlows = function () {
        var self = this;
        apiGet(API + '/flows').then(function (res) {
            if (res && res.success && res.data && res.data.flows) {
                self.flows = res.data.flows;
                self.renderManage();
            }
        });
    };

    /* 批次时间展示：MM-DD HH:mm */
    function fmtBatchTime(ts) {
        ts = parseInt(ts, 10) || 0;
        if (!ts) return '';
        var d = new Date(ts * 1000);
        function p(n) { return (n < 10 ? '0' : '') + n; }
        return (d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
    }

    /* 批次选择器：该流程各次运行（批次）；点选切换 run_id 过滤。
       defaultAll=true 表示「最近批次」按钮（不带 run_id，取全流程聚合的首批）。 */
    FlowApp.prototype.renderBatchBar = function (batches, activeRunId, latestRunId) {
        var self = this;
        if (!batches || !batches.length) return null;
        var wrap = el('div', 'af-del-batches');
        wrap.appendChild(el('span', 'af-del-batches-label', '批次'));
        var sel = el('select', 'af-del-batch-select');
        sel.title = '按月/日批次切换查看该流程各次运行的产物';
        // 「全部批次」选项：_delRunId==0 时选中，展示按批次倒序分组的集中视图
        var allOpt = document.createElement('option');
        allOpt.value = '0';
        allOpt.textContent = '全部批次 · 倒序汇总';
        if (!(parseInt(activeRunId, 10) > 0)) allOpt.selected = true;
        sel.appendChild(allOpt);
        batches.forEach(function (b) {
            var opt = document.createElement('option');
            opt.value = String(b.run_id);
            var st = b.status === 'done' ? '✓' : (b.status === 'failed' ? '✗' : (b.status === 'running' ? '▶' : '·'));
            opt.textContent = st + ' ' + (fmtBatchTime(b.created_time) || ('run#' + b.run_id))
                + ' · run#' + b.run_id + ' · ' + (b.deliverable_count || 0) + ' 项';
            if (parseInt(activeRunId, 10) === parseInt(b.run_id, 10)) opt.selected = true;
            sel.appendChild(opt);
        });
        sel.addEventListener('change', function () {
            self._delRunId = parseInt(sel.value, 10) || 0;
            self._delAutoLatest = false;
            self._delPage = 1;
            self.loadDeliverables(self._delFlowId);
        });
        wrap.appendChild(sel);
        // 「全部批次」快捷切换
        var allBtn = el('button', 'af-del-batch-all', this._delRunId > 0 ? '全部批次' : '仅最近批次');
        allBtn.type = 'button';
        allBtn.title = this._delRunId > 0 ? '汇总展示该流程全部批次产物（按批次倒序）' : '当前只看最近批次，点此展开全部';
        allBtn.addEventListener('click', function () {
            self._delRunId = self._delRunId > 0 ? 0 : (latestRunId || 0);
            self._delAutoLatest = false;
            self._delPage = 1;
            self.loadDeliverables(self._delFlowId);
        });
        wrap.appendChild(allBtn);
        return wrap;
    };

    FlowApp.prototype.loadDeliverables = function (fid) {
        var self = this;
        if (!this.$delList) return;
        this.$delList.innerHTML = '';
        this.$delList.appendChild(el('div', 'af-del-empty', '加载中…'));
        if (this.$delSub) this.$delSub.textContent = '';
        var runId = parseInt(this._delRunId, 10) || 0;
        var url = API + '/deliverables?flow_id=' + fid + '&limit=200' + (runId > 0 ? ('&run_id=' + runId) : '');
        apiGet(url).then(function (res) {
            if (self._delFlowId !== fid) return; // 已切换流程
            self.$delList.innerHTML = '';
            var items = (res && res.data && res.data.deliverables) || [];
            var batches = (res && res.data && res.data.batches) || [];
            // 最近批次 run_id：batches 已时间倒序，取首个有产物的批次（无则首个）
            var latestRun = 0;
            for (var bi = 0; bi < batches.length; bi++) {
                if ((batches[bi].deliverable_count || 0) > 0) { latestRun = parseInt(batches[bi].run_id, 10) || 0; break; }
            }
            if (!latestRun && batches.length) latestRun = parseInt(batches[0].run_id, 10) || 0;
            // 初次打开未指定批次 → 定位到最近批次
            if (!runId && latestRun > 0 && self._delAutoLatest !== false) {
                self._delRunId = latestRun;
                self._delAutoLatest = false;
                self.loadDeliverables(fid);
                return;
            }
            if (!items.length) {
                if (batches.length) self.$delList.appendChild(self.renderBatchBar(batches, self._delRunId, latestRun) || document.createComment(''));
                self.$delList.appendChild(el('div', 'af-del-empty',
                    (self._delRunId > 0 ? ('该批次（run#' + self._delRunId + '）') : '该流程') + '暂无产物记录'));
                return;
            }
            // 批次选择器
            var bar = self.renderBatchBar(batches, self._delRunId, latestRun);
            if (bar) self.$delList.appendChild(bar);

            // 全部批次模式（_delRunId==0）：按批次(run)倒序分组展示批次目录；
            // 仅最近批次模式（_delRunId>0）：items 已被后端按 run 过滤，直接平铺。
            var grouping = !runId;

            // 「最近一批产物」：items 已整体时间倒序，首个产物的 run 即最近一批（后端 batches 同为倒序判断一致）
            var itemsLatestRun = items.length ? (parseInt(items[0].run_id, 10) || 0) : 0;

            // 非最近批次的「最新批次」提示：落在历史批次时，明确提示可一键回到最近批次（用户不易察觉当前不在最新批）
            if (runId > 0 && itemsLatestRun > 0 && latestRun > 0 && runId < latestRun) {
                var backBar = el('div', 'af-del-batch-hint');
                backBar.appendChild(el('span', 'af-del-batch-hint-t',
                    '正在查看历史批次 run#' + runId + '（最近一批为 run#' + latestRun + '）'));
                var backBtn = el('button', 'af-del-batch-back', '回到最近批次');
                backBtn.type = 'button';
                backBtn.addEventListener('click', function () {
                    self._delRunId = latestRun;
                    self._delPage = 1;
                    self.loadDeliverables(fid);
                });
                backBar.appendChild(backBtn);
                self.$delList.appendChild(backBar);
            }

            if (grouping) {
                // 按 run 分组；批次顺序 = 批次创建时间倒序（最近批次在最上，带「最近」标），
                // 与批次下拉一致。不能用 items 出现顺序——后端把实体产物(视频/图片)排在文档前，
                // 按出现顺序会把含视频的旧批次顶到前面、把纯文档的最近批次挤到最后。
                var byRun = {};
                items.forEach(function (d) {
                    var r = parseInt(d.run_id, 10) || 0;
                    if (!byRun[r]) byRun[r] = [];
                    byRun[r].push(d);
                });
                var createdByRun = {};
                batches.forEach(function (b) { createdByRun[parseInt(b.run_id, 10)] = parseInt(b.created_time, 10) || 0; });
                var runOrder = Object.keys(byRun).map(function (k) { return parseInt(k, 10); });
                runOrder.sort(function (ra, rb) {
                    // batches 中不存在的 run 兜底用 0；再按 run_id 大者靠前
                    var ta = createdByRun[ra] || 0, tb = createdByRun[rb] || 0;
                    if (tb !== ta) return tb - ta;
                    return rb - ra;
                });
                if (self.$delSub) {
                    self.$delSub.textContent = items.length + ' 项 · ' + runOrder.length + ' 批';
                }
                runOrder.forEach(function (r) {
                    var batchMeta = null;
                    for (var mi = 0; mi < batches.length; mi++) {
                        if (parseInt(batches[mi].run_id, 10) === r) { batchMeta = batches[mi]; break; }
                    }
                    var stIcon = batchMeta
                        ? (batchMeta.status === 'done' ? '✓' : (batchMeta.status === 'failed' ? '✗' : (batchMeta.status === 'running' ? '▶' : '·')))
                        : '·';
                    var head = el('div', 'af-del-batch-head');
                    var isLatest = (r === latestRun);
                    head.appendChild(el('span', 'af-del-batch-head-title',
                        stIcon + ' 批次 run#' + r + (batchMeta ? (' · ' + (fmtBatchTime(batchMeta.created_time) || '')) : '')));
                    head.appendChild(el('span', 'af-del-batch-head-count', (byRun[r].length || 0) + ' 项'));
                    if (isLatest) head.appendChild(el('span', 'af-del-batch-head-latest', '最近'));
                    self.$delList.appendChild(head);
                    byRun[r].forEach(function (d) {
                        var item = self.deliverableItem(d);
                        self.$delList.appendChild(item);
                        if (self._delFocusId && parseInt(d.deliverable_id, 10) === self._delFocusId) {
                            self.toggleDelPreview(item);
                            item.scrollIntoView({ block: 'nearest' });
                        }
                    });
                });
                self._delFocusId = 0;
                return;
            }

            if (self.$delSub) self.$delSub.textContent = items.length + ' 项';
            // 产物分页：每页 20 条
            var delPageSize = 20;
            var delPages = Math.max(1, Math.ceil(items.length / delPageSize));
            var delPage = Math.max(1, Math.min(delPages, self._delPage || 1));
            self._delPage = delPage;
            var focusItem = null;
            var firstItem = null;
            items.slice((delPage - 1) * delPageSize, delPage * delPageSize).forEach(function (d) {
                var item = self.deliverableItem(d);
                self.$delList.appendChild(item);
                if (!firstItem) firstItem = item;
                if (self._delFocusId && parseInt(d.deliverable_id, 10) === self._delFocusId) focusItem = item;
            });
            // 产物抽屉默认收起预览——打开即展开会把列表挤到第二屏，用户还没看清单就被占据；
            // 点击条目标题才展开预览（focusItem 深链场景除外，仍自动展开定位）
            var autoItem = focusItem || null;
            if (autoItem) {
                self.toggleDelPreview(autoItem);
                if (focusItem) focusItem.scrollIntoView({ block: 'nearest' });
            }
            if (delPages > 1) {
                self.$delList.appendChild(self.renderPager({
                    total: items.length,
                    page: delPage,
                    pageSize: delPageSize,
                    onPage: function (p) { self._delPage = p; self.loadDeliverables(fid); },
                }));
            }
            self._delFocusId = 0;
        });
    };

    FlowApp.prototype.deliverableItem = function (d) {
        var self = this;
        var item = el('div', 'af-del-item dlv-item');
        item._dlvData = d;
        var badge = deliverableKindBadge(d);
        var top = el('div', 'af-del-top');
        top.style.cursor = 'pointer';
        top.title = '点击展开/收起产物预览';
        // 文件类型图标：一眼定位视频/图片/PDF/文档等
        var iconEl = el('span', 'af-del-fileicon', badge.icon);
        iconEl.title = badge.label + (badge.ext ? '（' + badge.ext + '）' : '');
        top.appendChild(iconEl);
        // REQ-076 点击收敛：产物名 → 产出管理中心对应详情（预览/下载/@ 都在那里）
        var nameA = el('a', 'af-del-name', d.name || ('#' + d.deliverable_id));
        nameA.href = '/agent/frontend/team?view=deliverables&dlv=' + encodeURIComponent(d.deliverable_id);
        nameA.title = '在产出管理中打开（预览/下载）';
        nameA.style.cssText = 'color:inherit;text-decoration:none';
        nameA.addEventListener('mouseenter', function () { nameA.style.textDecoration = 'underline'; });
        nameA.addEventListener('mouseleave', function () { nameA.style.textDecoration = 'none'; });
        nameA.addEventListener('click', function (e) { e.stopPropagation(); });
        top.appendChild(nameA);
        top.appendChild(el('span', 'af-del-kindtag', badge.label));
        top.appendChild(el('span', 'af-del-badge', 'v' + String(d.version || '1').replace(/^v/i, '')));
        if (d.status) top.appendChild(el('span', 'af-del-badge st-' + esc(d.status), esc(d.status)));
        // 产物标签：发布/验收节点写入，按严重程度着色（已发布等完成态绿色）
        if (window.AgentDeliverableUI && window.AgentDeliverableUI.tagWrap) {
            var tagWrap = window.AgentDeliverableUI.tagWrap(d);
            if (tagWrap) top.appendChild(tagWrap);
        }
        // 孤儿产物：来源会话/流程已被删除但用户选择保留——徽标提示便于后续管理
        if (parseInt(d.origin_deleted_at, 10) > 0) {
            var originKind = d.origin_type === 'flow' ? '流程' : '会话';
            var badge = el('span', 'af-del-badge af-flow-origin', '来源:' + originKind + '「' + esc(d.origin_label || '?') + '」已删');
            badge.title = '来源' + originKind + '已删除，本产物为保留快照，可在后台交付物台账继续管理';
            top.appendChild(badge);
        }
        // R355 发布 URL 一行可见：deliverable.url 非空（发布台账纪律①的落点）
        // 直接在产物行渲染可点击链接 chip——用户「发布了哪些 url」不必展开详情
        if (d.url && /^https?:\/\//i.test(String(d.url))) {
            var urlA = el('a', 'af-del-urlchip', '🔗 ' + String(d.url).replace(/^https?:\/\//i, '').slice(0, 48));
            urlA.href = String(d.url);
            urlA.target = '_blank';
            urlA.rel = 'noopener noreferrer';
            urlA.title = String(d.url);
            urlA.addEventListener('click', function (e) { e.stopPropagation(); });
            top.appendChild(urlA);
        }
        top.appendChild(el('span', 'af-del-caret', '▸'));
        top.addEventListener('click', function () { self.toggleDelPreview(item); });
        item.appendChild(top);
        var meta = [];
        if (d.type) meta.push(esc(d.type));
        meta.push('run#' + (d.run_id || 0) + (d.node_key ? ' · ' + esc(d.node_key) : ''));
        meta.push(fmtTimeAgo(d.created_time));
        item.appendChild(el('div', 'af-del-meta', meta.join(' · ')));
        var exp = el('div', 'af-del-expand');
        exp.hidden = true;
        item.appendChild(exp);
        item._dlvExp = exp;
        return item;
    };

    /* 产物行内展开：按需取 detail（file_url/session 标记）→ 格式识别预览，不滚页 */
    FlowApp.prototype.toggleDelPreview = function (item) {
        var self = this;
        var exp = item._dlvExp;
        var d = item._dlvData || {};
        if (!exp) return;
        if (!exp.hidden) {
            exp.hidden = true;
            item.classList.remove('af-del-item-open');
            return;
        }
        // 手风琴：展开本项前先收起同抽屉内其它已展开项
        var siblings = item.parentNode ? item.parentNode.querySelectorAll('.af-del-item-open') : [];
        Array.prototype.forEach.call(siblings, function (sib) {
            if (sib === item) return;
            sib.classList.remove('af-del-item-open');
            if (sib._dlvExp) { sib._dlvExp.hidden = true; }
        });
        exp.hidden = false;
        item.classList.add('af-del-item-open');
        exp.innerHTML = '';
        exp.appendChild(el('div', 'af-del-empty', '加载预览…'));
        var did = parseInt(d.deliverable_id, 10) || 0;
        apiGet('/agent/api/v1/deliverable/detail?id=' + did).then(function (res) {
            var full = (res && res.success && res.data) ? res.data : d;
            exp.innerHTML = '';
            self.renderDelPreview(exp, full, did);
        }).catch(function () {
            exp.innerHTML = '';
            self.renderDelPreview(exp, d, did);
        });
    };

    /* 产物预览渲染：先按 detail 渲染；若为 path 型文本产物正文为空，
       经 file 接口取真实文件内容再渲染（修复「点开文档一片空白」）。 */
    FlowApp.prototype.renderDelPreview = function (exp, full, did) {
        // 会话标记 + 下载条
        var bar = el('div', 'af-del-pbar');
        if (window.AgentDeliverableUI) {
            var chip = window.AgentDeliverableUI.sessionChip(full);
            if (chip) bar.appendChild(chip);
        }
        var dl = el('a', 'af-del-link', '⬇ 下载');
        dl.href = '/agent/api/v1/deliverable/download?id=' + encodeURIComponent(did);
        dl.setAttribute('download', '');
        bar.appendChild(dl);
        exp.appendChild(bar);
        if (!window.AgentDeliverableUI) {
            if (full.content) {
                var det = el('details', null, '');
                det.open = true;
                det.appendChild(el('summary', null, '查看内容'));
                det.appendChild(el('div', 'af-del-content', full.content));
                exp.appendChild(det);
            }
            return;
        }
        var prevEl = window.AgentDeliverableUI.previewEl(full, {});
        exp.appendChild(prevEl);
        // path 型文本产物：正文为空 → 取文件内容补渲染
        var emptyContent = !String(full.content || '').trim();
        if (emptyContent && window.AgentDeliverableUI.isTextualPath(full)) {
            fetch('/agent/api/v1/deliverable/file?id=' + encodeURIComponent(did), { credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.text() : ''; })
                .then(function (text) {
                    if (!text) { return; }
                    var filled = Object.assign({}, full, { content: text });
                    var newer = window.AgentDeliverableUI.previewEl(filled, {});
                    if (prevEl.parentNode === exp) exp.replaceChild(newer, prevEl);
                })
                .catch(function () {});
        }
    };

    FlowApp.prototype.showLog = function () {
        this.$log.classList.add('show');
        this.$log.innerHTML = '';
    };
    FlowApp.prototype.hideLog = function () {
        this.$log.classList.remove('show');
        this.$log.innerHTML = '';
    };
    FlowApp.prototype.logLine = function (text, cls) {
        var line = el('div', cls ? ('lg-' + cls) : '', text);
        this.$log.appendChild(line);
    };

    /* SSE 流事件即时节点状态（本窗口运行）：写入 _sseNodeState overlay，
       deriveNodeBadge 作为 DB 轮询（liveNodeInfo）未覆盖时的回退信号。
       运行开始处传 '' 清空（与旧 DOM 清零语义一致）。 */
    FlowApp.prototype.setNodeStatus = function (nodeKey, state) {
        if (!this._sseNodeState) this._sseNodeState = {};
        if (!state) {
            delete this._sseNodeState[nodeKey];
        } else {
            this._sseNodeState[nodeKey] = state;
        }
        this.updateNodeBadge(nodeKey);
    };

    /* ---------- 节点异常（文件锁 30min 双节点标记） ----------
       ⚠ 独立徽标已删：阻塞语义并入状态徽章（deriveNodeBadge 的 st-blocked + title 详情），
       此处只负责数据装载 + 全量徽章重刷。 */
    FlowApp.prototype.applyAnomalyData = function (anomalies, locks) {
        var map = {};
        (anomalies || []).forEach(function (a) {
            if (a && a.node_key) map[a.node_key] = a;
        });
        this.anomalies = map;
        this.locks = locks || [];
        var self = this;
        Object.keys(this.nodeBadgeEls || {}).forEach(function (k) { self.updateNodeBadge(k); });
    };

    /* ---------- 流程复制 / 导出 / 导入（分享） ---------- */

    FlowApp.prototype.duplicateFlow = function () {
        var self = this;
        if (!this.flowId) { notify('请先选择一个流程'); return; }
        // 模板实例禁止复制（2026-12-07 立法）：模板继承流程的唯一合法
        // 复制路径是「再继承一次模板」——手动复制会绕过变量补全与版本追踪
        if (this.sourceTemplateId > 0) {
            notify('该流程由系统模板继承生成，禁止手动复制。请通过「新建流程 → 模板推荐 → 继承」创建新实例');
            return;
        }
        apiPost(API + '/duplicate', { flow_id: this.flowId }).then(function (res) {
            if (!res || !res.success) { notify((res && res.msg) || '复制失败'); return; }
            // BUG-34：服务端「已复制」此前被静默吞掉——用户只看到画布跳变不知发生了什么
            notify('' + (res.msg || '已复制') + '，已打开副本', 'success');
            self.init();
            if (res.data && res.data.flow_id) self.guardSwitch(function () { this.openFlow(res.data.flow_id); });
        }).catch(notifyNetFail('复制'));
    };

    FlowApp.prototype.exportFlow = function () {
        var self = this;
        if (!this.flowId) { notify('请先选择一个流程'); return; }
        apiGet(API + '/export?id=' + this.flowId).then(function (res) {
            if (!res || !res.success || !res.data) { notify((res && res.msg) || '导出失败'); return; }
            var blob = new Blob([JSON.stringify(res.data, null, 2)], { type: 'application/json' });
            var a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = (self.$name.value || ('flow_' + self.flowId)) + '.flow.json';
            document.body.appendChild(a);
            a.click();
            setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
            // BUG-34：下载静默进行（浏览器下载栏不显眼），必须给完成回执——与 chat /export 同口径
            notify('流程已导出 ' + a.download + '（下载已开始）', 'success');
        }).catch(notifyNetFail('导出'));
    };

    FlowApp.prototype.importFlow = function () {
        var self = this;
        var input = document.createElement('input');
        input.type = 'file';
        input.accept = '.json,application/json';
        input.addEventListener('change', function () {
            var file = input.files && input.files[0];
            if (!file) return;
            var reader = new FileReader();
            reader.onload = function () {
                var payload;
                try {
                    payload = JSON.parse(String(reader.result || ''));
                } catch (e) {
                    notify('文件不是合法 JSON');
                    return;
                }
                apiPost(API + '/import', payload).then(function (res) {
                    if (!res || !res.success) { notify((res && res.msg) || '导入失败'); return; }
                    // BUG-34：导入成功零确认——与 URL 安装同口径补回执
                    notify('' + (res.msg || '流程已导入为草稿副本'), 'success');
                    self.init();
                    if (res.data && res.data.flow_id) self.guardSwitch(function () { this.openFlow(res.data.flow_id); });
                }).catch(notifyNetFail('导入'));
            };
            reader.readAsText(file);
        });
        input.click();
    };

    /* ---------- 删除流程（带资产选择） ---------- */

    /* 删除流程的资产选择弹层：保留（默认，产物打来源快照便于后续在产物台账管理）
       或级联删除关联产物。执行日志（运行记录）一律随流程删除 */
    FlowApp.prototype.askFlowDeleteAssets = function (fid, fname) {
        var self = this;
        if (!fid) return;
        var old = document.getElementById('af-del-assets-pop');
        if (old) old.remove();
        var mask = el('div', 'af-modal-mask');
        mask.id = 'af-del-assets-pop';
        var box = el('div', 'af-modal');
        box.style.maxWidth = '460px';
        var head = el('div', 'af-modal-head');
        head.appendChild(el('span', 'af-modal-title', '删除流程「' + esc(fname) + '」'));
        var x = el('button', 'af-modal-x', '×');
        x.type = 'button';
        head.appendChild(x);
        box.appendChild(head);
        var body = el('div', 'af-modal-body');
        body.appendChild(el('div', 'af-sched-hint',
            '流程定义与全部运行记录将删除（不可恢复）。该流程产出的关联产物如何处理？'));
        var label = el('label', null);
        label.style.cssText = 'display:flex;align-items:flex-start;gap:8px;font-size:12.5px;cursor:pointer;margin-bottom:6px;color:var(--af-text,#eee)';
        var cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.id = 'af-del-assets-cb';
        cb.style.marginTop = '2px';
        label.appendChild(cb);
        var span = document.createElement('span');
        span.innerHTML = '同时删除关联产物（不可恢复）<br><span style="opacity:.65;font-size:11.5px">不勾选=保留产物，并在产物台账标记来源便于以后管理</span>';
        label.appendChild(span);
        body.appendChild(label);
        box.appendChild(body);
        var foot = el('div', 'af-modal-foot');
        var cancelBtn = el('button', null, '取消');
        cancelBtn.type = 'button';
        var okBtn = el('button', 'af-btn-danger', '删除流程');
        okBtn.type = 'button';
        foot.appendChild(cancelBtn);
        foot.appendChild(okBtn);
        box.appendChild(foot);
        mask.appendChild(box);
        document.body.appendChild(mask);
        var close = function () { mask.remove(); document.removeEventListener('keydown', onKey); };
        var onKey = function (e) { if (e.key === 'Escape') close(); };
        document.addEventListener('keydown', onKey);
        x.addEventListener('click', close);
        cancelBtn.addEventListener('click', close);
        mask.addEventListener('click', function (e) { if (e.target === mask) close(); });
        okBtn.addEventListener('click', function () {
            var withAssets = !!cb.checked;
            close();
            self.deleteFlow(fid, withAssets);
        });
    };

    FlowApp.prototype.deleteFlow = function (fid, withAssets) {
        var self = this;
        apiPost(API + '/delete', { flow_id: fid, with_assets: withAssets ? 1 : 0 }).then(function (res) {
            if (!res || !res.success) { notify((res && res.msg) || '删除失败'); return; }
            var a = (res.data && res.data.assets) || {};
            notify('流程已删除（产物删 ' + (a.deleted || 0) + ' / 保留标记 ' + (a.orphaned || 0) + '）');
            if (fid === self.flowId) {
                self.flowId = 0;
                // 详情区展示的正是被删流程：收起避免僵尸画布
                self.hideDetail();
            }
            self.init();
        }).catch(notifyNetFail('删除'));
    };

    /* ---------- 分享 / URL 安装 ---------- */

    FlowApp.prototype.shareFlow = function () {
        var self = this;
        if (!this.flowId) { notify('请先选择一个流程'); return; }
        apiPost(API + '/share', { flow_id: this.flowId }).then(function (res) {
            if (!res || !res.success || !res.data) { notify((res && res.msg) || '分享失败'); return; }
            var path = res.data.install_url || (window.location.pathname + '?share=' + res.data.share_token);
            var url = window.location.origin + path;
            // BUG-281：剪贴板失败（权限拒绝/非安全上下文）不能报「已复制」假回执——区分成败两路。
            var copied = function () { notify('分享链接已生成并复制：\n' + url + '\n\n打开该链接的用户将安装一份草稿副本。', 'success'); };
            var copyFailed = function () { notify('分享链接已生成但复制失败（浏览器拒绝剪贴板访问），请手动复制：\n' + url); };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(url).then(copied, copyFailed);
            } else {
                var ta = document.createElement('textarea');
                ta.value = url;
                document.body.appendChild(ta);
                ta.select();
                var ok = false;
                try { ok = document.execCommand('copy'); } catch (e) {}
                ta.remove();
                (ok ? copied : copyFailed)();
            }
        }).catch(notifyNetFail('分享'));
    };

    FlowApp.prototype.installFromUrl = function () {
        var self = this;
        // BUG-42：原生 prompt → agentPrompt 非阻塞弹层（原生 prompt 阻塞线程且样式穿越）
        window.agentPrompt('粘贴流程链接或 .flow.json 地址：\n（支持本站分享链接，或任意 http(s) JSON 地址）', '', function (url) {
            if (!url) return;
            url = String(url).trim();
            if (!url) return;
            apiPost(API + '/import-url', { url: url }).then(function (res) {
                if (!res || !res.success) { notify((res && res.msg) || '安装失败'); return; }
                // BUG-34：安装成功零确认——用户面对画布跳变无解释
                notify('' + (res.msg || '流程已安装为草稿副本'), 'success');
                self.init();
                if (res.data && res.data.flow_id) self.guardSwitch(function () { this.openFlow(res.data.flow_id); });
            }).catch(notifyNetFail('安装'));
        }, { title: '从链接安装流程' });
    };

    function streamPayload(event) {
        if (!event) return {};
        if (typeof event.data !== 'string') {
            return event.data && typeof event.data === 'object' ? event.data : {};
        }
        try {
            const data = JSON.parse(event.data);
            return data && typeof data === 'object' ? data : {};
        } catch (e) {
            return {};
        }
    }

    /* 终态失败文案统一口径：任务终态事件载荷为 {error_code, reason}（runner 结算持久化，
       ResumableTaskRunnerStore::persistTerminalResult），历史消费端按 p.error/p.message
       读取恒空串——失败行渲成「回合失败：」空白。归一化补齐兼容字段：
       reason 是人话正文，error_code 是机器码，括号附原始码便于排查。 */
    function failureText(p) {
        p = p && typeof p === 'object' ? p : {};
        var reason = String(p.reason || p.error || p.message || '').trim();
        var code = String(p.error_code || '').trim();
        if (!reason && code) reason = code;
        if (reason && code && reason.indexOf(code) < 0 && code !== 'agent_turn_failed') {
            return reason + '（' + code + '）';
        }
        return reason;
    }

    FlowApp.prototype.runFlow = function () {
        var self = this;
        var inputText = (this.$input.value || '').trim();
        if (this.running) return;
        // 模板实例未补全变量禁止运行（2026-12-07）：服务端 postRun 同闸，
        // 前端先拦并直接拉起变量补全向导，少走一次无效往返
        if (this.hasUnresolvedVars && this.flowId) {
            notify('流程存在未解析变量，先补全变量再运行');
            this.showVariableWizard(this.flowId, this._unresolvedVars || []);
            return;
        }
        // 先冲刷画布自动保存：新建流程/未落库改动先持久化，flowId 才有效
        this.flushAutoSave().then(function () {
            if (!self.flowId) { notify('请先保存流程'); return; }
            self.runPreflight(inputText);
        });
    };

    /* 启动预检（REQ-启动智能化）：缺参流程先向用户收集信息，齐全才启动。
       verdict=ready → 直接启动；ask → 运行面板内联表单逐节点收集；
       blocked → 如实提示原因。 */
    FlowApp.prototype.runPreflight = function (inputText, answers) {
        var self = this;
        var payload = { flow_id: this.flowId, input_text: inputText || '' };
        if (answers) payload.answers = answers;
        apiPost(API + '/run-preflight', payload).then(function (res) {
            if (!res || !res.success || !res.data) {
                notify((res && res.msg) || '启动预检失败');
                return;
            }
            var pf = res.data;
            if (pf.verdict === 'blocked') {
                notify(pf.question || '流程当前不可启动');
                self.logLine('⛔ ' + (pf.question || '流程当前不可启动'), 'warn');
                return;
            }
            if (pf.verdict === 'ready') {
                self.hideRunAskForm();
                self._runFlowExec(pf.effective_input || inputText);
                return;
            }
            if (pf.verdict === 'ask') {
                self.showRunAskForm(pf, inputText);
                return;
            }
            notify('预检返回未知状态');
        }).catch(function () {
            notify('启动预检请求失败，请重试');
        });
    };

    /* 缺参收集表单：运行面板内联渲染，逐节点一个输入框 + 自由补充；
       「收集完毕启动」带 answers 二次预检（服务端合并输入）；
       「直接运行」空答案提交 = 按流程既定目标执行。 */
    FlowApp.prototype.showRunAskForm = function (pf, baseInput) {
        var self = this;
        this.hideRunAskForm();
        if (this.$runPanel && this._focusMode) this.setRunPanelOpen(true);
        var form = el('div', 'af-ask');
        form.id = 'afRunAskForm';
        var head = el('div', 'af-ask-head');
        head.appendChild(el('span', 'af-ask-icon', '🤖'));
        head.appendChild(el('span', 'af-ask-title', '启动前还需要一些信息'));
        form.appendChild(head);
        if (pf.question) {
            var q = el('div', 'af-ask-question', pf.question);
            form.appendChild(q);
        }
        var inputs = {};
        (pf.nodes || []).forEach(function (n) {
            var row = el('div', 'af-ask-node');
            row.appendChild(el('label', 'af-ask-node-label',
                '节点「' + (n.label || n.node_key) + '」' +
                (n.input_prompt ? '——' + n.input_prompt : '')));
            var ta = document.createElement('textarea');
            ta.className = 'af-ask-input';
            ta.placeholder = n.input_prompt || '填写该节点需要的信息';
            row.appendChild(ta);
            inputs[n.node_key] = ta;
            form.appendChild(row);
        });
        var freeLabel = el('label', 'af-ask-node-label', '补充说明（可选）');
        var freeTa = document.createElement('textarea');
        freeTa.className = 'af-ask-input af-ask-free';
        freeTa.placeholder = '其他想交代给流程的信息，可留空';
        form.appendChild(freeLabel);
        form.appendChild(freeTa);
        var ops = el('div', 'af-ask-ops');
        var go = el('button', 'af-ask-go', '✓ 收集完毕，启动');
        go.type = 'button';
        go.addEventListener('click', function () {
            var answers = { _free: (freeTa.value || '').trim() };
            var filled = 0;
            Object.keys(inputs).forEach(function (k) {
                answers[k] = (inputs[k].value || '').trim();
                if (answers[k]) filled++;
            });
            if (!filled && !(answers._free)) {
                notify('请至少填写一项信息，或点「直接运行」');
                return;
            }
            go.disabled = true;
            go.textContent = '预检中…';
            self.runPreflight(baseInput, answers);
        });
        var skip = el('button', 'af-ask-skip', '直接运行（按既定目标）');
        skip.type = 'button';
        skip.title = '不补充信息，按流程节点既定目标执行';
        skip.addEventListener('click', function () {
            skip.disabled = true;
            self.runPreflight(baseInput, { _free: '' });
        });
        var cancel = el('button', 'af-ask-cancel', '取消');
        cancel.type = 'button';
        cancel.addEventListener('click', function () { self.hideRunAskForm(); });
        ops.appendChild(go); ops.appendChild(skip); ops.appendChild(cancel);
        form.appendChild(ops);
        // 插入运行面板顶部（输入行之前）
        var runRow = this.$runPanel ? this.$runPanel.querySelector('.af-run-row') : null;
        if (this.$runPanel && runRow) {
            this.$runPanel.insertBefore(form, runRow);
        } else if (this.$runPanel) {
            this.$runPanel.appendChild(form);
        }
    };

    FlowApp.prototype.hideRunAskForm = function () {
        var old = document.getElementById('afRunAskForm');
        if (old && old.parentNode) old.parentNode.removeChild(old);
    };

    /* ---------- BUG-79 运行事件轮询器（stream 接口模仿） ----------
       浏览器 runtime_task.start 时代：CLIENT_LEASE 任务，关页/切页 10 分钟后被
       watchdog 以 client_lease_expired 整杀——「流程已启动，可在面板查看」从未兑现。
       现为：POST /agent/api/v1/flow/run 服务端以 system 身份起跑（关页不死），
       前端经 task-events 旁观端点 2s 游标轮询消费事件。
       模仿 SSE stream 的三件接口（addEventListener/start/cancel），
       运行事件处理链（wireRunStream 全量 handler）新旧通道零改动复用。 */
    function createRunPoller(taskId) {
        var listeners = {};
        var timer = null;
        var cursor = 0;
        var stopped = false;
        var cancelRequested = false;
        var terminalLaps = 0;
        var TERMINAL = ['completed', 'failed', 'cancelled', 'expired', 'recovery_unsafe', 'event_backlog_limit'];
        var poller = {
            addEventListener: function (name, fn) {
                (listeners[name] || (listeners[name] = [])).push(fn);
            },
            start: function () {
                if (timer) return poller;
                tick();
                timer = setInterval(tick, 2000);
                return poller;
            },
            stop: function () {
                stopped = true;
                if (timer) { clearInterval(timer); timer = null; }
            },
            /* 取消语义与 SSE 时代一致：只发送停止意图，终态事件仍由服务端下发——
               run 账本/事件链完整。本地不做「假死」收尾。 */
            cancel: function (reason) {
                if (cancelRequested) return;
                cancelRequested = true;
                apiPost(API + '/cancel-run', { task_id: taskId }).then(function (res) {
                    if (!res || !res.success) {
                        cancelRequested = false;
                        notify((res && res.msg) || '停止请求失败');
                    }
                }).catch(function () {
                    cancelRequested = false;
                    notify('停止请求失败：网络错误');
                });
            },
        };
        function dispatch(name, payload) {
            payload = payload && typeof payload === 'object' ? payload : {};
            // task-events 终态载荷为 {status, error_code, reason}（runner 终态持久化），
            // SSE 时代前端读 p.error/p.message——归一化补齐，handler 零改动
            if (name === 'failed') {
                if (!payload.error) payload.error = payload.reason || payload.error_code || '';
                if (!payload.message) payload.message = payload.error;
            }
            var event = { data: payload };
            var ls = listeners[name] || [];
            for (var i = 0; i < ls.length; i++) {
                try { ls[i](event); } catch (e) {}
            }
        }
        function tick() {
            if (stopped) return;
            if (document.visibilityState === 'hidden') return;
            apiGet(API + '/task-events?task_id=' + encodeURIComponent(taskId) + '&after_seq=' + cursor + '&limit=500')
                .then(function (res) {
                    if (stopped || timer === null) return;
                    if (!res || !res.success || !res.data) return;
                    var data = res.data;
                    var events = data.events || [];
                    var latestSeq = parseInt(data.latest_seq, 10) || 0;
                    // 追水跳进：中途接入/后台滞留后积压过深（>1200 seq），跳到尾部附近——
                    // 实时体验优先于完整回放，完整过程由运行详情/日志面板兜底
                    if (latestSeq - cursor > 1200) {
                        cursor = Math.max(0, latestSeq - 600);
                        events = [];
                    }
                    var terminalSeen = '';
                    for (var i = 0; i < events.length; i++) {
                        var ev = events[i];
                        if (!ev) continue;
                        var seq = parseInt(ev.seq, 10) || 0;
                        var name = String(ev.event || '');
                        if (name) dispatch(name, ev.data);
                        if (seq > cursor) cursor = seq;
                        if (TERMINAL.indexOf(name) >= 0) terminalSeen = name;
                    }
                    var st = String(data.status || '');
                    if (terminalSeen || TERMINAL.indexOf(st) >= 0) {
                        if (!terminalSeen) {
                            // 状态权威兜底：终态事件写库滞后于状态翻转时补齐，
                            // 限 5 个轮询周期防无限挂起
                            if (++terminalLaps >= 5) {
                                dispatch(st, { status: st, reason: '' });
                                poller.stop();
                            }
                            return;
                        }
                        poller.stop();
                        return;
                    }
                    terminalLaps = 0;
                })
                .catch(function () {});
        }
        return poller;
    }

    FlowApp.prototype._runFlowExec = function (inputText) {
        var self = this;

        this.running = true;
        this.$run.disabled = true;
        this.$run.textContent = '运行中…';
        this.showLog();
        // 全屏模式下：运行胶囊点亮呼吸点 + 自动展开运行面板看日志
        if (this.$runDock) this.$runDock.classList.add('running');
        if (this._focusMode) this.setRunPanelOpen(true);
        this.logLine('启动流程运行…', 'info');
        // 重新运行即重置：上一轮 liveNodeInfo 终态（badge/live 行）立即清掉，
        // 否则新 run 的 node_runs 尚未落库期间，上一轮 done/failed 残留误导
        // （用户反馈 2026-11-28：重跑时节点仍显示上次状态不合理）。
        // _liveRunId 归 0 使在途的旧 run detail fetch 因 id 不匹配被丢弃；
        // 新一轮状态由事件 overlay（即时）+ 4s 轮询到新 run 后（DB 终态）接管。
        this.liveNodeInfo = {};
        this._liveRunId = 0;
        this._liveActive = false;
        // 间隙期抑制：新 run 行落库前，pollActiveRun 不得回画最近一次历史终态
        // （抑制在轮询接管新 run 时解除）
        this._suppressHistoryPaint = true;
        this.applyLiveNodes();
        this.nodes.forEach(function (n) { self.setNodeStatus(n.node_key, ''); });
        // 新一轮运行：上一轮旁观/回放积压作废，事件流从新 run 起算
        this._rfBacklog = [];

        // BUG-79：服务端 system 起跑（detached）——关页/切页不再杀死运行。
        // 事件消费走 task-events 旁观轮询（createRunPoller 模仿 stream 接口）。
        apiPost(API + '/run', {
            flow_id: self.flowId,
            input_text: inputText,
            request_id: 'flow_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 10),
            // 执行模式随启动请求下发（2026-12-11）：页面徽标必须真正决定节点执行位置
            exec_mode: self.execMode === 'server' ? 'server' : 'detached',
        }).then(function (res) {
            if (!res || !res.success || !res.data || !res.data.task_id) {
                self.logLine('启动失败: ' + ((res && res.msg) || '服务无响应'), 'err');
                self.finishRun();
                return;
            }
            self.logLine('✔ 流程已启动（服务端运行，关页不影响执行）', 'ok');
            var stream = createRunPoller(String(res.data.task_id));
            self._wireRunStream(stream);
            stream.start();
        }).catch(function (err) {
            self.logLine('启动失败: ' + (err && err.message ? err.message : '网络错误'), 'err');
            self.finishRun();
        });
    };

    /* 中途接入进行中的运行：重开面板/跨窗口旁观——pollActiveRun 发现 active run
       带 task_id 且本窗口无事件通道时调用。完整历史回放（游标从 0 起，
       积压过深时 poller 内部追水跳进）。 */
    FlowApp.prototype._attachActiveRun = function (taskId) {
        if (!taskId || this._activeStream || this.running) return;
        this.running = true;
        this.$run.textContent = '运行中…';
        this.updateRunBtn();
        if (this.$runDock) this.$runDock.classList.add('running');
        this._rfBacklog = [];
        this.logLine('▶ 接入进行中的运行（旁观模式）', 'info');
        var stream = createRunPoller(String(taskId));
        this._wireRunStream(stream);
        stream.start();
    };

    /* 运行事件处理链：fresh 启动与旁观接入共用——node/sub_node 前缀事件全量订阅、
       日志行/节点状态/运行过程面板转发。stream 为 SSE 式接口对象（addEventListener）。 */
    FlowApp.prototype._wireRunStream = function (stream) {
        var self = this;
        // 节点回合事件全量订阅：node_*/sub_node_* 前缀 + 顶层流程事件，
        // 与后端 FlowRunner 'node_'+type / 'sub_'+type 转发一一对应，
        // 任何事件都不允许被前端丢弃
        var NODE_PROC = [
            'agent_info', 'tool_call', 'tool_result', 'tool_request',
            'iteration', 'agent_status', 'team_dispatch', 'mention_reply',
            'goal_round', 'approval_request', 'approval_result',
        ];
        var eventNames = [
            'flow_start', 'flow_done', 'node_start', 'node_done', 'node_error', 'node_retry',
            'sub_flow_done', 'attempt_reset',
            'completed', 'failed', 'cancelled', 'expired',
            'recovery_unsafe', 'event_backlog_limit', 'terminal',
        ];
        ['node_', 'sub_node_'].forEach(function (pre) {
            NODE_PROC.forEach(function (k) { eventNames.push(pre + k); });
            eventNames.push(pre + 'chunk', pre + 'thinking');
        });
        // 停止按钮入口：把活动流句柄挂到实例上，runFeed 的「停止」按钮可调用
        self._activeStream = stream;
        if (self._rf) {
            if (self._rf.stopBtn) {
                self._rf.stopBtn.disabled = false;
                self._rf.stopBtn.style.display = '';
            }
            if (self._rf.go) self._rf.go.disabled = true;
        }
        var on = function (name, fn) {
            stream.addEventListener(name, function (event) { fn(streamPayload(event)); });
        };
                // REQ-108：同一流全量转发到右侧运行过程面板（多监听非侵入）
                eventNames.forEach(function (nm) {
                    stream.addEventListener(nm, function (event) { self.runFeedEvent(nm, streamPayload(event)); });
                });
                var finish = function () {
                    self.finishRun();
                };
                // 节点实时输出行：chunk/thinking 按 node_key 各占一条原地刷新的
                // 活行（尾部截断防 DOM 膨胀），节点结束后保留为该节点的输出留痕
                var liveLines = {};
                var tail = function (s, n) {
                    s = String(s || '');
                    return s.length > n ? '…' + s.slice(-n) : s;
                };
                var liveSlot = function (key) {
                    return liveLines[key] || (liveLines[key] = { think: null, out: null, thinkText: '', outText: '' });
                };
                var onNodeStream = function (kind) {
                    return function (p) {
                        var key = p.node_key || '?';
                        var slot = liveSlot(key);
                        if (kind === 'thinking') {
                            if (!slot.think) {
                                slot.think = el('div', 'lg-live lg-think', '');
                                self.$log.appendChild(slot.think);
                            }
                            slot.thinkText += (p.content || p.chunk || '');
                            slot.think.textContent = '💭 ' + tail(slot.thinkText, 300);
                        } else {
                            if (!slot.out) {
                                slot.out = el('div', 'lg-live lg-out', '');
                                self.$log.appendChild(slot.out);
                            }
                            slot.outText += (p.chunk || '');
                            slot.out.textContent = tail(slot.outText, 600);
                        }
                        self.$log.scrollTop = self.$log.scrollHeight;
                    };
                };
                // 过程事件 → 日志行（REQ-108 起与运行过程面板共用模块级实现）
                var procText = runProcText;
                ['node_', 'sub_node_'].forEach(function (pre) {
                    on(pre + 'chunk', onNodeStream('chunk'));
                    on(pre + 'thinking', onNodeStream('thinking'));
                    NODE_PROC.forEach(function (k) {
                        on(pre + k, function (p) {
                            var text = procText(k, p);
                            if (!text) return;
                            var key = p.node_key ? ('[' + p.node_key + '] ') : '';
                            var cls = (k === 'tool_result' && p.success === false) ? 'err' : 'info';
                            self.logLine(key + text, cls);
                            self.$log.scrollTop = self.$log.scrollHeight;
                        });
                    });
                });
                on('node_start', function (p) {
                    var key = p.node_key || '';
                    self.setNodeStatus(key, 'running');
                    self.logLine('▶ 节点 ' + key + ' (' + (p.role_name || '') + ') 开始', 'info');
                    self.$log.scrollTop = self.$log.scrollHeight;
                });
                on('node_done', function (p) {
                    var key = p.node_key || '';
                    self.setNodeStatus(key, 'done');
                    self.logLine('✔ 节点 ' + key + ' 完成', 'ok');
                    self.$log.scrollTop = self.$log.scrollHeight;
                });
                on('node_error', function (p) {
                    var key = p.node_key || '';
                    self.setNodeStatus(key, 'error');
                    self.logLine('✘ 节点 ' + key + ' 失败: ' + (p.error || ''), 'err');
                    self.$log.scrollTop = self.$log.scrollHeight;
                });
                // 节点自我重试：非永久性错误最多 3 次尝试，间隔退避（对标 Claude Code 重试内核）
                on('node_retry', function (p) {
                    var key = p.node_key || '';
                    self.logLine('↻ 节点 ' + key + ' 第 ' + (p.attempt || '?') + '/' + (p.max_attempts || 3) + ' 次重试'
                        + (p.category ? '（' + p.category + '）' : '')
                        + (p.sleep ? '，等待 ' + p.sleep + 's' : '')
                        + (p.error ? ' — ' + p.error : ''), 'warn');
                    self.$log.scrollTop = self.$log.scrollHeight;
                });
                on('sub_flow_done', function (p) {
                    self.logLine('■ 子流程节点 ' + (p.node_key || '') + ' 完成', 'ok');
                });
                on('attempt_reset', function (p) {
                    self.logLine('↻ 运行恢复重试（attempt ' + (p.attempt || '?') + '）', 'warn');
                    liveLines = {};
                });
                on('flow_done', function () {
                    self.logLine('■ 流程完成', 'ok');
                });
                on('event_backlog_limit', function () {
                    self.logLine('⚠ 事件积压超限，日志可能不完整', 'warn');
                });
                on('completed', function () { finish(); });
                on('failed', function (p) {
                    self.logLine('✘ 运行失败: ' + ((p && (p.error || p.message)) || ''), 'err');
                    finish();
                });
                on('cancelled', function () { finish(); });
                on('expired', function () { finish(); });
                // 恢复不安全终态（重启次数耗尽）：SSE 时代无 handler，running 态永挂——
                // 轮询通道下必须收尾解锁
                on('recovery_unsafe', function (p) {
                    self.logLine('✘ 运行恢复失败（已达重启上限）', 'err');
                    finish();
                });
                on('terminal', function () { finish(); });
    };

    /* 运行按钮状态：空画布（无流程且无节点）禁用，避免误点后才 alert；
       UX 验收修复：暂停/停用流程与行内按钮同口径禁用，不再放用户过去撞后端错误 */
    FlowApp.prototype.updateRunBtn = function () {
        var empty = !this.flowId && this.nodes.length === 0;
        var st = this.$status ? (this.$status.value || '') : '';
        var blocked = st === 'disabled' || st === 'paused';
        this.$run.disabled = !!(this.running || empty || blocked);
        this.$run.title = this.running ? ''
            : empty ? '请先新建或选择一个流程'
            : st === 'paused' ? '流程已暂停，恢复后才能运行'
            : st === 'disabled' ? '流程已禁用，启用后才能运行'
            : '';
    };

    FlowApp.prototype.finishRun = function () {
        this.running = false;
        this._activeStream = null;
        this.updateRunBtn();
        this.$run.textContent = '▶ 运行流程';
        if (this.$runDock) this.$runDock.classList.remove('running');
        if (this._rf && this._rf.stopBtn) {
            this._rf.stopBtn.style.display = 'none';
            this._rf.stopBtn.disabled = true;
        }
        this.loadRuns();
    };

    /* ================= REQ-108 运行过程面板 =================
       领头节点 ▶ 直接运行；右侧抽屉流式展示智能体运行过程
       （节点流转/思考/输出/工具调用），事件来自 runFeedEvent 转发 */

    /* 领头节点 ▶ 点击：开面板 + 按需立即启动 */
    FlowApp.prototype.nodeRunClick = function (node, e) {
        if (e && e.stopPropagation) e.stopPropagation();
        var st = this.$status ? (this.$status.value || '') : '';
        if (st === 'paused') { notify('流程已暂停，恢复后才能运行'); return; }
        if (st === 'disabled') { notify('流程已禁用，启用后才能运行'); return; }
        this.openRunFeed();
        if (this.running) return; // 面板已开，正在跑的过程持续流入
        var inputText = (this.$input.value || '').trim();
        if (inputText) {
            var self = this;
            this.flushAutoSave().then(function () {
                if (!self.flowId) { notify('请先保存流程'); return; }
                self._runFlowExec(inputText);
            });
        } else if (this._rfInput) {
            this._rfInput.focus();
        }
    };

    /* 面板懒创建：head(状态chip+标题+关闭) / 输入行 / 事件feed */
    FlowApp.prototype.openRunFeed = function () {
        if (this._rf) {
            this._rf.root.classList.add('open');
            return;
        }
        var self = this;
        var root = el('div', 'af-runfeed');
        var head = el('div', 'af-runfeed-head');
        var chip = el('span', 'af-runfeed-chip', '待命');
        head.appendChild(chip);
        head.appendChild(el('span', 'af-runfeed-title', '运行过程'));
        var close = el('button', 'af-runfeed-close', '\u00d7');
        close.type = 'button';
        close.title = '收起面板';
        close.addEventListener('click', function () { root.classList.remove('open'); });
        head.appendChild(close);
        root.appendChild(head);

        var row = el('div', 'af-runfeed-inputrow');
        var input = el('input', 'af-runfeed-input');
        input.type = 'text';
        input.placeholder = '输入需求（整个流程的原始输入，会依次传给各节点）';
        input.value = (this.$input && this.$input.value || '').trim();
        var go = el('button', 'af-runfeed-go', '开始运行');
        go.type = 'button';
        var stopBtn = el('button', 'af-runfeed-stop', '停止');
        stopBtn.type = 'button';
        stopBtn.style.display = 'none';
        stopBtn.disabled = true;
        stopBtn.title = '取消当前运行';
        stopBtn.addEventListener('click', function () {
            if (self._activeStream && typeof self._activeStream.cancel === 'function') {
                self.logLine('⏹ 用户请求停止运行', 'warn');
                try { self._activeStream.cancel('user_requested'); } catch (e) {}
            } else {
                notify('当前没有可停止的运行');
            }
        });
        var start = function () {
            var text = (input.value || '').trim();
            if (!text) { notify('请输入需求'); input.focus(); return; }
            if (self.running) { notify('运行进行中'); return; }
            self.flushAutoSave().then(function () {
                if (!self.flowId) { notify('请先保存流程'); return; }
                self._runFlowExec(text);
            });
        };
        go.addEventListener('click', start);
        input.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') start(); });
        row.appendChild(input);
        row.appendChild(go);
        row.appendChild(stopBtn);
        root.appendChild(row);

        var feed = el('div', 'af-runfeed-feed');
        feed.appendChild(el('div', 'af-rf-empty', '尚未运行。输入需求后点「开始运行」，这里会实时展示各节点智能体的思考、输出与工具调用过程。'));
        root.appendChild(feed);
        document.body.appendChild(root);
        requestAnimationFrame(function () { root.classList.add('open'); });
        this._rf = { root: root, chip: chip, feed: feed, go: go, stopBtn: stopBtn, sections: {}, live: {} };
        this._rfInput = input;
        // 运行先于面板启动（顶栏 ▶ / 节点外入口）：面板后开时补显示停止按钮并锁运行按钮
        if (this.running && this._activeStream && stopBtn) {
            stopBtn.disabled = false;
            stopBtn.style.display = '';
            go.disabled = true;
        }
        // 旁观接入/面板晚开的积压事件补放：重开页面接入进行中运行后，
        // 用户第一次打开抽屉就能看到此前的过程，而不是空提示
        if (this._rfBacklog && this._rfBacklog.length) {
            var backlog = this._rfBacklog;
            this._rfBacklog = [];
            for (var bi = 0; bi < backlog.length; bi++) {
                this.runFeedEvent(backlog[bi][0], backlog[bi][1]);
            }
        }
    };

    /* 运行事件渲染入口：stream 全量转发至此。
       面板未建（旁观接入/运行先于首次打开）时事件入 _rfBacklog 积压，
       openRunFeed 首次创建时补放——否则重开面板接入的用户打开抽屉只见空提示。 */
    FlowApp.prototype.runFeedEvent = function (name, p) {
        var rf = this._rf;
        if (!rf) {
            var bl = this._rfBacklog;
            if (bl && bl.length < 600) bl.push([name, p]);
            return;
        }
        p = p || {};
        var feed = rf.feed;
        // 空态提示在首个真实事件到达时即退场（旁观接入中途回放未必有 flow_start，
        // 不能依赖 innerHTML 重置那一处清理）
        var hint = feed.querySelector('.af-rf-empty');
        if (hint) hint.remove();
        var scroll = function () { feed.scrollTop = feed.scrollHeight; };
        var tail = function (t, n) { t = String(t || ''); return t.length > n ? '\u2026' + t.slice(-n) : t; };
        var setChip = function (text, cls) {
            rf.chip.textContent = text;
            rf.chip.className = 'af-runfeed-chip' + (cls ? ' ' + cls : '');
        };
        var section = function (key, label) {
            if (rf.sections[key]) return rf.sections[key];
            var sec = el('div', 'af-rf-sec');
            var h = el('div', 'af-rf-sec-head', '\u25b6 ' + key + (label ? ' \u00b7 ' + label : ''));
            sec.appendChild(h);
            var body = el('div', 'af-rf-sec-body');
            sec.appendChild(body);
            feed.appendChild(sec);
            rf.sections[key] = { root: sec, head: h, body: body, label: label || '', liveThink: null, liveOut: null, thinkText: '', outText: '' };
            return rf.sections[key];
        };
        var secOf = function (key) {
            return rf.sections[key] || section(key, '');
        };
        var line = function (sec, text, cls) {
            var d = el('div', 'af-rf-line' + (cls ? ' ' + cls : ''), text);
            (sec ? sec.body : feed).appendChild(d);
            scroll();
            return d;
        };

        // 顶层流程事件
        if (name === 'flow_start') {
            feed.innerHTML = '';
            rf.sections = {};
            setChip('运行中', 'st-running');
            rf.go.disabled = true;
            line(null, '\u25b6 流程启动', 'sys');
            scroll();
            return;
        }
        if (name === 'flow_done' || name === 'completed') {
            if (name === 'flow_done') line(null, '\u25a0 流程完成', 'ok');
            setChip('完成', 'st-ok');
            rf.go.disabled = false;
            scroll();
            return;
        }
        if (name === 'failed') {
            line(null, '\u2718 运行失败: ' + (p.error || p.message || ''), 'err');
            setChip('失败', 'st-err');
            rf.go.disabled = false;
            scroll();
            return;
        }
        if (name === 'cancelled' || name === 'expired' || name === 'terminal') {
            // 终态锁：completed/failed 已定性则不被流结束信号覆盖
            if (rf.chip.className.indexOf('st-ok') < 0 && rf.chip.className.indexOf('st-err') < 0) {
                setChip('已结束', 'st-err');
            }
            rf.go.disabled = false;
            return;
        }
        if (name === 'attempt_reset') {
            line(null, '\u21bb 运行恢复重试（attempt ' + (p.attempt || '?') + '）', 'warn');
            return;
        }
        if (name === 'event_backlog_limit') {
            line(null, '\u26a0 事件积压超限，过程可能不完整', 'warn');
            return;
        }

        // 节点流转
        if (name === 'node_start') {
            var sec1 = section(p.node_key || '?', p.role_name || '');
            line(sec1, '\u25b6 开始', 'sys');
            return;
        }
        if (name === 'node_done') {
            var sec2 = secOf(p.node_key || '?');
            sec2.head.textContent = '\u2714 ' + (p.node_key || '?') + (sec2.label ? ' \u00b7 ' + sec2.label : '');
            sec2.head.classList.add('done');
            line(sec2, '\u2714 完成', 'ok');
            return;
        }
        if (name === 'node_error') {
            var sec3 = secOf(p.node_key || '?');
            sec3.head.classList.add('error');
            line(sec3, '\u2718 失败: ' + (p.error || ''), 'err');
            return;
        }
        if (name === 'sub_flow_done') {
            line(null, '\u25a0 子流程节点 ' + (p.node_key || '') + ' 完成', 'ok');
            return;
        }

        // 节点级过程事件（node_* / sub_node_* 前缀）
        var m = /^(sub_node_|node_)(.+)$/.exec(name);
        if (!m) return;
        var kind = m[2];
        var sec = secOf(p.node_key || '?');
        if (kind === 'chunk' || kind === 'thinking') {
            // 活行：原地刷新，尾部截断防 DOM 膨胀
            var isThink = kind === 'thinking';
            var slot = isThink ? sec.liveThink : sec.liveOut;
            if (!slot) {
                slot = el('div', 'af-rf-line af-rf-live ' + (isThink ? 'tp' : 'out'));
                sec.body.appendChild(slot);
                if (isThink) sec.liveThink = slot; else sec.liveOut = slot;
            }
            if (isThink) {
                sec.thinkText += (p.content || p.chunk || '');
                slot.textContent = '\ud83d\udcad ' + tail(sec.thinkText, 300);
            } else {
                sec.outText += (p.chunk || '');
                slot.textContent = tail(sec.outText, 600);
            }
            scroll();
            return;
        }
        var text = runProcText(kind, p);
        if (text) {
            var cls = (kind === 'tool_result' && p.success === false) ? 'err' : (kind.indexOf('tool') === 0 ? 'tool' : 'info');
            line(sec, text, cls);
        }
    };

    /* ================= 画布会话抽屉 ================= */

    var CHAT_API = '/agent/api/v1/chat';
    var CHAT_MODE_LABEL = { build: '生成', assist: '节点助手', task: '角色对话', dispatch: '派单', optimize: '优化提示词', live: '实时会话' };
    var CHAT_MODE_HINT = {
        build: '描述你想要的流程，助手会直接在画布上创建/调整节点',
        assist: '助手只能修改当前节点及其下游，不能触碰上级节点',
        task: '你在和节点绑定的角色直接对话，可让它执行节点任务',
        dispatch: '输入任务需求，点击发送后作为 AgentTask 派给节点角色执行',
        optimize: '输入优化要求后点击发送；留空发送 = 全面优化，结果回填节点提示词',
        live: '该实例的真实会话：队列任务/流程节点工作实时可见，可直接发消息',
    };

    FlowApp.prototype.graphSig = function () {
        try { return JSON.stringify(this.buildGraph()); } catch (e) { return ''; }
    };

    /* 顶栏名称/描述/项目/牵头签名：自动保存一并落库（status 属于发布语义，只走手动保存） */
    FlowApp.prototype.metaSig = function () {
        var n = this.$name ? (this.$name.value || '') : '';
        var d = this.$desc ? (this.$desc.value || '') : '';
        var p = this.$project ? (this.$project.value || '0') : '0';
        var l = this.$leadRole ? (this.$leadRole.value || '0') : '0';
        return n + '|' + d + '|' + p + '|' + l;
    };

    FlowApp.prototype.isDirty = function () {
        var metaDirty = this.metaSig() !== (this.savedMetaSig || '');
        if (!this.flowId) return this.nodes.length > 0 || metaDirty;
        return this.graphSig() !== this.savedSig || metaDirty;
    };

    /* ---------- 本地 undo/redo（Ctrl+Z / Ctrl+Shift+Z） ----------
       快照栈存 buildGraph() 结果 + metaSig；撤销恢复 nodes 与表单字段。
       只存 50 步防内存膨胀；结构性操作（增删移/拖拽结束/排列）入栈，
       文本输入（prompt_override 等）走 input 事件也入栈但去抖。 */

    /* BUG-37：撤销/重做的可发现性——纯键盘快捷键用户对画布有 undo 能力零感知。
       zoombar 内 ↶/↷ 按钮常驻，栈空禁用；每次栈变更重刷禁用态。 */
    FlowApp.prototype.paintUndoRedo = function () {
        if (this.$undoBtn) this.$undoBtn.disabled = !(this._undoStack && this._undoStack.length);
        if (this.$redoBtn) this.$redoBtn.disabled = !(this._redoStack && this._redoStack.length);
    };

    FlowApp.prototype._pushUndo = function (nodesJson) {
        if (!this._undoStack) this._undoStack = [];
        if (!this._redoStack) this._redoStack = [];
        // 去抖：连续两次快照 sig 相同则不入栈
        // nodesJson 可传「变更前」的 nodes 序列化（拖拽在 pointerup 时坐标已变，
        // 必须用 pointerdown 时抓取的快照才能让 undo 还原到拖拽前位置）
        var snap = {
            nodes: nodesJson ? JSON.parse(nodesJson) : JSON.parse(JSON.stringify(this.nodes)),
            name: this.$name ? this.$name.value : '',
            desc: this.$desc ? this.$desc.value : '',
            project: this.$project ? this.$project.value : '0',
            status: this.$status ? this.$status.value : 'draft',
        };
        var sig = JSON.stringify(snap.nodes) + '|' + snap.name + '|' + snap.desc + '|' + snap.project;
        if (this._lastUndoSig === sig) return;
        this._lastUndoSig = sig;
        this._undoStack.push(snap);
        if (this._undoStack.length > 50) this._undoStack.shift();
        this._redoStack = [];
        this.paintUndoRedo();
    };

    FlowApp.prototype._restoreSnap = function (snap) {
        this.nodes = JSON.parse(JSON.stringify(snap.nodes));
        if (this.$name) this.$name.value = snap.name || '';
        if (this.$desc) this.$desc.value = snap.desc || '';
        if (this.$project) this.$project.value = snap.project || '0';
        if (this.$status) this.$status.value = snap.status || 'draft';
        this.renderCanvas();
        this.queueAutoSave(true);
    };

    FlowApp.prototype.undo = function () {
        if (!this._undoStack || !this._undoStack.length) { notify('没有可撤销的操作'); return; }
        if (!this._redoStack) this._redoStack = [];
        // 当前状态入 redo 栈
        var cur = {
            nodes: JSON.parse(JSON.stringify(this.nodes)),
            name: this.$name ? this.$name.value : '',
            desc: this.$desc ? this.$desc.value : '',
            project: this.$project ? this.$project.value : '0',
            status: this.$status ? this.$status.value : 'draft',
        };
        this._redoStack.push(cur);
        var snap = this._undoStack.pop();
        this._restoreSnap(snap);
        notify('已撤销');
        this.paintUndoRedo();
    };

    FlowApp.prototype.redo = function () {
        if (!this._redoStack || !this._redoStack.length) { notify('没有可重做的操作'); return; }
        if (!this._undoStack) this._undoStack = [];
        var cur = {
            nodes: JSON.parse(JSON.stringify(this.nodes)),
            name: this.$name ? this.$name.value : '',
            desc: this.$desc ? this.$desc.value : '',
            project: this.$project ? this.$project.value : '0',
            status: this.$status ? this.$status.value : 'draft',
        };
        this._undoStack.push(cur);
        var snap = this._redoStack.pop();
        this._restoreSnap(snap);
        notify('已重做');
        this.paintUndoRedo();
    };

    /* ---------- 画布自动保存 ----------
       节点助手/角色对话/派单/提示词优化等服务端接口按 node_key 查已落库 graph；
       画布任何变更防抖（800ms）或即时落库，保证「新加节点立即成为空节点」。
       immediate=true 用于结构性操作（增删移/拖拽/自动排列），文本输入走防抖。 */
    FlowApp.prototype.queueAutoSave = function (immediate) {
        var self = this;
        this.paintSaveState('dirty');
        if (this._autoSaveTimer) { clearTimeout(this._autoSaveTimer); this._autoSaveTimer = null; }
        if (immediate === true) { this.flushAutoSave(); return; }
        this._autoSaveTimer = setTimeout(function () {
            self._autoSaveTimer = null;
            self.flushAutoSave();
        }, 800);
    };

    /* 保存状态指示：dirty（有未保存改动）/ saving（保存中）/ saved（已保存）
       挂在 flowMeta 旁，用户不用猜「保存」按钮和自动保存谁生效 */
    FlowApp.prototype.paintSaveState = function (state) {
        if (!this.$meta) return;
        var old = this.$meta.querySelector('.af-save-state');
        if (old) old.remove();
        var label = { dirty: '● 未保存', saving: '… 保存中', saved: '✓ 已保存' }[state];
        if (!label) return;
        var s = el('span', 'af-save-state', label);
        s.dataset.s = state;
        this.$meta.appendChild(s);
    };

    /* 立即冲刷待保存变更；返回 Promise<boolean>（true=已干净或保存成功）。
       并发调用共享同一在途请求，期间新变更排队补一次。 */
    FlowApp.prototype.flushAutoSave = function () {
        var self = this;
        if (this._autoSaveTimer) { clearTimeout(this._autoSaveTimer); this._autoSaveTimer = null; }
        if (this._autoSavePromise) {
            this._autoSaveAgain = true;
            return this._autoSavePromise;
        }
        if (!this.isDirty()) return Promise.resolve(true);
        if (!this.flowId && this.nodes.length === 0) return Promise.resolve(true); // 无节点不建空流程
        this.paintSaveState('saving');
        var p = apiPost(API + '/canvas-sync', {
            flow_id: this.flowId || 0,
            name: this.$name ? (this.$name.value || '').trim() : '',
            description: this.$desc ? (this.$desc.value || '') : '',
            project_id: this.$project ? (parseInt(this.$project.value, 10) || 0) : 0,
            lead_role_id: this.$leadRole ? (parseInt(this.$leadRole.value, 10) || 0) : 0,
            graph: this.buildGraph(),
            base_version: this.flowVersion || 0,
        }).then(function (res) {
            if (res && res.success && res.data) {
                self.flowId = res.data.flow_id;
                self.flowVersion = res.data.version;
                if (self.$meta) self.$meta.textContent = 'v' + res.data.version;
                self.renderStatusChip();
                self.savedSig = self.graphSig();
                self.savedMetaSig = self.metaSig();
                self.loadFlows();
                self.hideStaleBadge();
                self.paintSaveState('saved');
                return true;
            }
            if (res && res.conflict) {
                // 服务端版本已被助手等推进：本地改动保留为脏，提示刷新而非静默覆盖
                self.showStaleBadge((res.data && res.data.version) || self.flowVersion);
                self.logLine('画布自动保存冲突：服务端已更新，请刷新画布', 'warn');
            } else {
                self.logLine('画布自动保存失败：' + ((res && res.msg) || '未知错误'), 'warn');
                // BUG-281：失败必复位为 dirty——否则 chip 永卡「… 保存中」假进度信号
                // （logLine 在常折叠的运行面板里用户零感知，dirty 才是诚实状态）。
                self.paintSaveState('dirty');
                notify('自动保存失败：' + ((res && res.msg) || '未知错误') + '，改动尚未落库');
            }
            return false;
        }).catch(function () {
            self.logLine('画布自动保存请求失败', 'warn');
            // BUG-281：网络层失败同样复位 dirty + toast，杜绝假进度。
            self.paintSaveState('dirty');
            notify('自动保存请求失败（网络错误或超时），改动尚未落库');
            return false;
        }).then(function (ok) {
            self._autoSavePromise = null;
            if (self._autoSaveAgain) {
                self._autoSaveAgain = false;
                return self.flushAutoSave(); // 返回 promise：本次结果跟随补存
            }
            return ok;
        });
        this._autoSavePromise = p;
        return p;
    };

    FlowApp.prototype.hideStaleBadge = function () {
        if (this.$canvasStale) this.$canvasStale.classList.remove('show');
    };

    FlowApp.prototype.showStaleBadge = function (version) {
        if (!this.$canvasStale) return;
        this.$canvasStale.textContent = '助手已更新画布至 v' + version + '，点击刷新（你有未保存修改）';
        this.$canvasStale.classList.add('show');
    };

    /**
     * 打开（或复用）画布会话抽屉。
     * mode: build=流程生成助手(全流) / assist=节点助手(当前+下游) / task=节点角色对话
     */
    FlowApp.prototype.openCanvasChat = function (mode, nodeKey, opts) {
        var self = this;
        opts = opts || {};
        // 离开 live 模式：停轮询清状态（canvas 会话与实例 live 互不兼容）
        this.stopLivePoll();
        this.paintLiveBar();
        apiPost(API + '/canvas-session', {
            flow_id: this.flowId || 0,
            mode: mode,
            node_key: nodeKey || '',
            name: opts.name || '',
            description: opts.description || '',
        }).then(function (res) {
            if (!res || !res.success || !res.data) {
                notify((res && res.msg) || '会话创建失败');
                return;
            }
            var d = res.data;
            // 草稿流程刚建出来：载入画布
            if (d.flow_id && d.flow_id !== self.flowId) {
                self.openFlow(d.flow_id);
            } else if (d.flow_id && self.flowId) {
                // 同流程但服务端可能已有更新（如助手上次改动）
                self.checkFlowVersion(true);
            }
            self.chat.sessionId = d.session_id;
            self.chat.mode = d.mode || mode;
            // node_key 优先取服务端回显，空则 fallback 到入参（保险——避免服务端异常时丢失绑定）
            self.chat.nodeKey = d.node_key || nodeKey || '';
            self.chat.flowId = d.flow_id;
            // 对话执行智能体 pin（多实例选择结果），每回合透传后端委托执行
            self.chat.agentCode = opts.agentCode || '';
            self.chat.agentLabel = opts.agentLabel || '';
            // 绑定节点展示名：assist/task 会话必须让用户看清当前作用节点
            self.chat.nodeLabel = '';
            if (self.chat.nodeKey) {
                var boundNode = null;
                (self.nodes || []).forEach(function (n) {
                    if (n.node_key === self.chat.nodeKey) boundNode = n;
                });
                if (boundNode) {
                    self.chat.nodeLabel = self.nodeTitle(boundNode, self.nodes.indexOf(boundNode));
                } else {
                    self.chat.nodeLabel = self.chat.nodeKey;
                }
            }
            self.paintChatBoundNode();
            // autoModelCode=服务端推荐（canvas-session 下发）；modelCode=当前生效值，
            // 用户在抽屉里切换后覆盖，sendChat 每回合透传
            self.chat.autoModelCode = self.defaultAutoModelCode(d.model_code || '');
            self.chat.modelCode = self.chat.autoModelCode;
            self.openChat();
            self.loadChatHistory();
        });
    };

    /**
     * 设置右侧面板三态：expanded / collapsed / hidden
     * hidden 仅移动端用；collapsed 是 32px 窄条；expanded 是默认展开
     */
    FlowApp.prototype.setChatPanelState = function (state, opts) {
        if (!this.$chat) return;
        if (['expanded', 'collapsed', 'hidden'].indexOf(state) < 0) state = 'expanded';
        this.chatPanelState = state;
        this.$chat.dataset.state = state;
        // 持久化（仅 expanded/collapsed；hidden 仅移动断点临时态，不写入）
        if (state !== 'hidden') {
            try { window.localStorage.setItem('afChatState', state); } catch (e) {}
        }
        // 兼容层：展开时同时加 .open class（保留向后兼容 1-2 个版本）
        if (state === 'expanded') {
            this.$chat.classList.add('open');
        } else {
            this.$chat.classList.remove('open');
        }
        // collapsed-bar 内 mode dot 同步当前 mode
        if (this.$chatModeDot) this.$chatModeDot.dataset.mode = this.chat.mode || 'build';
        this.paintChatBoundNode();
        // live 轮询生命周期随面板折叠/展开：折叠停轮询（聊天.live 状态保留），
        // 展开时若仍在 live 且轮询已死则复活
        if ((state === 'collapsed' || state === 'hidden') && this._liveTimer) {
            clearInterval(this._liveTimer);
            this._liveTimer = null;
        }
        if (state === 'expanded' && this.chat.mode === 'live' && this.chat.live && !this._liveTimer) {
            this.startLivePoll();
        }
    };

    FlowApp.prototype.getChatPanelState = function () {
        return this.chatPanelState || 'expanded';
    };

    /**
     * 统一 mode 入口：build/assist/task/dispatch/optimize 五态。
     * 仅设置 chat.mode 并重绘 Tab/context/once 三行——不创建/重建 sessionId。
     * 配套 openCanvasChat 完成会话生命周期（节点按钮触发 / 手动 tab 点击都需要先 setMode 再 openCanvasChat）。
     */
    FlowApp.prototype.setChatMode = function (mode) {
        if (['build', 'assist', 'task', 'dispatch', 'optimize'].indexOf(mode) < 0) return;
        this.chat.mode = mode;
        this.paintChatTabs();
        if (this.$chatModeDot) this.$chatModeDot.dataset.mode = mode;
        // 折叠窄条三图标：当前模式高亮（收起态只剩图标，必须能看出在哪个 tab）
        if (this.$chat) {
            this.$chat.querySelectorAll('.af-chat-collapsed-tab').forEach(function (btn) {
                btn.classList.toggle('active', btn.getAttribute('data-collapsed-mode') === mode);
            });
        }
    };

    /**
     * 切换 mode Tab：build/assist/task 三选。
     * dispatch/optimize 是一次性动作不进 Tab——由原 openNodeActionChat 触发，仅显示 alert 行。
     * 无论是否有绑定节点，先切 mode + 重绘 Tab（active 高亮）；然后再决定是否需要 openCanvasChat 建会话。
     */
    FlowApp.prototype.switchChatMode = function (mode, opts) {
        opts = opts || {};
        if (['build', 'assist', 'task'].indexOf(mode) < 0) return;
        // 离开 live：assist/task 无节点路径不会走 openCanvasChat，必须在此停轮询
        if (this.chat.mode === 'live') {
            this.stopLivePoll();
            this.paintLiveBar();
        }
        // 先切 mode + 高亮 Tab（即使无节点也要让用户感知已切到该 mode）
        this.setChatMode(mode);
        // 空态时按新 mode 重播引导示例
        this.seedChatEmptyGuide();
        // assist/task 无节点时禁用发送
        if ((mode === 'assist' || mode === 'task') && !this.chat.nodeKey && !opts.nodeKey) {
            // 不清空，但禁用输入；提示用户先点击节点
            if (this.$chatInput) this.$chatInput.disabled = true;
            if (this.$chatSend) this.$chatSend.disabled = true;
        } else {
            if (this.$chatInput) this.$chatInput.disabled = false;
            if (this.$chatSend) this.$chatSend.disabled = false;
        }
        // 同步 placeholder（assist 无节点时会覆写为「请先点击画布上的节点」）
        this.paintChatInputPlaceholder();
        // 同节点同 mode：不重建 sessionId（兼容 UC-C4）
        // 跨节点/跨模式：让 openCanvasChat 自然重建
        if (opts.nodeKey) {
            this.openCanvasChat(mode, opts.nodeKey, opts);
        } else if (mode === 'build') {
            this.openCanvasChat('build', '', opts);
        }
    };

    /** mode Tab 行 + context 行 + once alert 行同步渲染 */
    FlowApp.prototype.paintChatTabs = function () {
        if (!this.$chatTabs) return;
        var mode = this.chat.mode || 'build';
        var self = this;
        this.$chatTabs.querySelectorAll('.af-chat-tab').forEach(function (tab) {
            var t = tab.dataset.mode;
            var active = (t === mode);
            tab.classList.toggle('active', active);
            // build 恒可用；assist/task 无节点时禁用
            if (t === 'build') {
                tab.disabled = false;
                tab.title = '';
            } else {
                var hasNode = !!self.chat.nodeKey;
                var canvasHasNodes = (self.nodes || []).length > 0;
                tab.disabled = !canvasHasNodes;
                tab.title = !canvasHasNodes ? '画布还没有节点' : (hasNode ? '' : '先双击节点卡展开，再点「🧭 助手」或「📋 派单」');
            }
        });
        // context 行：assist/task 且有绑定节点时显示
        if (this.$chatContext) {
            var showCtx = (mode === 'assist' || mode === 'task') && this.chat.nodeKey && this.chat.nodeLabel;
            this.$chatContext.hidden = !showCtx;
            if (showCtx && this.$chatContextName) {
                this.$chatContextName.textContent = '当前节点：' + this.chat.nodeLabel;
            }
        }
        // once alert：dispatch/optimize 显示
        if (this.$chatOnce) {
            var isOnce = (mode === 'dispatch' || mode === 'optimize');
            this.$chatOnce.hidden = !isOnce;
            if (isOnce) {
                this.$chatOnce.dataset.m = mode;
                if (this.$chatOnceText) {
                    this.$chatOnceText.textContent = mode === 'dispatch'
                        ? '派单模式 · 一次性，发送后回切'
                        : '优化提示词模式 · 一次性，发送后回切';
                }
            }
        }
        // collapsed-bar mode dot
        if (this.$chatModeDot) this.$chatModeDot.dataset.mode = mode;
    };

    /* ---------- 节点实时智能体会话（live 模式） ----------
       单击节点卡头 → 右侧聊天面板切 live：实例分体的真实会话（队列任务/引导语/
       手动对话的连续历史）+ 正在执行的工作实时叠加（实例 chat_turn / 本节点 flow run
       的 runtime task 事件，2s 游标轮询 task-events 旁观端点——SSE 严格 owner 匹配，
       cron/后台任务无法订阅，轮询是唯一可行通道）。
       用户自己发的消息仍走 sendChat SSE 逐 token（owner 匹配天然可用）。 */

    FlowApp.prototype.openNodeLive = function (nodeKey, agentCode) {
        var self = this;
        if (!nodeKey || !this.flowId) return;
        var url = API + '/node-live?flow_id=' + this.flowId + '&node_key=' + encodeURIComponent(nodeKey);
        if (agentCode) url += '&agent_code=' + encodeURIComponent(agentCode);
        apiGet(url).then(function (res) {
            if (!res || !res.success || !res.data) {
                // R352 人类习惯语义：点节点 = 想跟这个节点说话。节点没有可对话实例
                // （角色无智能体/未绑定角色/实例会话不存在）时不能只有一行 toast 死寂——
                // 降级打开节点助手会话，用户始终落在「能说话的界面」上
                var failMsg = (res && res.msg) || '';
                notify(failMsg ? (failMsg + '——已为你打开节点助手') : '实时会话加载失败——已为你打开节点助手');
                self.openCanvasChat('assist', nodeKey, {});
                return;
            }
            var d = res.data;
            // R354 失败直达：点节点未指定实例时，若会话清单里有失败归属会话且
            // 默认选中的不是它——直接改开到失败会话（用户点失败节点就是要看错误，
            // 不该先落在健康会话上再手动翻）。仅首轮重定向一次（带 agentCode 后
            // 不再进入此分支，无循环）。
            if (!agentCode && Array.isArray(d.sessions_list) && d.sessions_list.length) {
                var failedRow = null;
                d.sessions_list.forEach(function (s) { if (s.run_failed && !failedRow) failedRow = s; });
                if (failedRow && failedRow.agent_code && failedRow.agent_code !== d.agent_code) {
                    self.openNodeLive(nodeKey, failedRow.agent_code);
                    return;
                }
            }
            // 切实例/切节点前停掉上一路轮询
            self.stopLivePoll();
            self.chat.mode = 'live';
            self.chat.sessionId = d.session_id;
            self.chat.nodeKey = nodeKey;
            self.chat.flowId = self.flowId;
            self.chat.agentCode = d.agent_code || '';
            var agentLabel = '';
            (d.agents || []).forEach(function (a) { if (a.code === d.agent_code) agentLabel = a.label; });
            self.chat.agentLabel = agentLabel || d.agent_code || '';
            var boundNode = null;
            (self.nodes || []).forEach(function (n) { if (n.node_key === nodeKey) boundNode = n; });
            self.chat.nodeLabel = boundNode ? self.nodeTitle(boundNode, self.nodes.indexOf(boundNode)) : nodeKey;
            self.chat.live = {
                nodeKey: nodeKey,
                agents: d.agents || [],
                sessionsList: d.sessions_list || [],
                agentCode: d.agent_code || '',
                roleName: d.role_name || '',
                activeTurn: d.active_turn || null,
                activeFlow: d.active_flow || null,
                archiveRun: d.latest_node_run || null,      // 最近 node run 输入/输出档案
                archiveConv: d.conversation || [],          // 运行会话中本节点 user/assistant 消息
                archiveShown: false,
                histWater: 0,          // 消息表水位（message_id）
                turnSeq: 0,            // chat_turn 事件游标
                flowSeq: 0,            // flow run 事件游标
                discoverIn: 0,         // 无活动时重新探测倒计时（tick 数）
                streamingEl: null,     // 流式正文气泡（live 渲染专用）
                streamingText: '',
                thinkEl: null,
                thinkBody: null,
                thinkText: '',
                mineTaskId: '',        // 本面板用户自发回合的 task_id（走 SSE，轮询不许重复渲染）
                sseAnswerText: '',     // 自发回合 SSE 渲染出的正文（history 增量同文去重）
                pendingUserEcho: '',   // 自发 user 消息乐观渲染内容（history 增量同文去重）
                pendingUserEchoAt: 0,
            };
            self.openChat();
            self.paintLiveBar();
            self.loadLiveHistory();
        });
    };

    /** live 历史装载：实例会话最近 50 条，渲染后记录水位启动轮询 */
    FlowApp.prototype.loadLiveHistory = function () {
        var self = this;
        var live = this.chat.live;
        if (!live || !this.chat.sessionId || !this.$chatMsgs) return;
        var sid = this.chat.sessionId;
        apiGet(CHAT_API + '/history?session_id=' + sid + '&limit=50').then(function (res) {
            // 面板可能已被切走/换会话——sessionId 校验防串台
            if (!self.chat.live || self.chat.sessionId !== sid) return;
            if (!res || !res.success || !res.data) return;
            var msgs = res.data.messages || [];
            self.$chatMsgs.innerHTML = '';
            var water = 0;
            msgs.forEach(function (m) {
                self.renderLiveMessage(m);
                var mid = parseInt(m.message_id, 10) || 0;
                if (mid > water) water = mid;
            });
            if (!msgs.length) {
                self.addChatMsg('system', '该实例还没有对话记录——发一条消息开始，或等它被派单/流程调用。');
            }
            self.renderLiveArchive();
            if (self.chat.live) {
                self.chat.live.histWater = water;
                self.startLivePoll();
            }
        });
    };

    /** live 消息渲染：user/assistant 气泡；tool 折叠为过程行（实例会话有大量工具活动） */
    FlowApp.prototype.renderLiveMessage = function (m) {
        if (!this.$chatMsgs || !m) return;
        var role = String(m.role || '');
        if (role === 'system') return;
        if (role === 'user') {
            // 自发消息乐观渲染防双份：60s 窗口内同文 user 消息视为同一行
            var liveU = this.chat.live;
            if (liveU && liveU.pendingUserEcho && liveU.pendingUserEcho === String(m.content || '')
                && (Date.now() - liveU.pendingUserEchoAt) < 60000) {
                liveU.pendingUserEcho = '';
                return;
            }
            this.addChatMsg('user', m.content || '', '');
            return;
        }
        if (role === 'tool') {
            // 历史工具消息折叠成独立过程行——每条消息自己的容器保证时序位置正确
            var skill = m.skill_code ? String(m.skill_code) : 'tool';
            var text = String(m.content || '');
            var brief = text.length > 90 ? text.slice(0, 90) + '…' : text;
            var proc = el('div', 'af-chat-proc');
            proc.appendChild(el('div', 'af-proc-line tool', '⚙ ' + skill + ' → ' + brief));
            this.$chatMsgs.appendChild(proc);
            this.$chatMsgs.scrollTop = this.$chatMsgs.scrollHeight;
            return;
        }
        // assistant：内容为空跳过（纯工具调用回合中间态）
        if (!m.content) return;
        var liveA = this.chat.live;
        // 自发回合 SSE 气泡与终态正文同文：就地升格（摘 streaming、补 meta），不叠第二份
        if (liveA && Array.isArray(liveA.streamBubbles) && liveA.streamBubbles.length) {
            var want = String(m.content);
            for (var bi = liveA.streamBubbles.length - 1; bi >= 0; bi--) {
                var mb = liveA.streamBubbles[bi];
                if (mb && mb.parentNode && String(mb.textContent || '') === want) {
                    mb.classList.remove('streaming');
                    if (m.model_code && !mb.querySelector('.af-chat-meta')) {
                        mb.appendChild(el('div', 'af-chat-meta', String(m.model_code)));
                    }
                    liveA.streamBubbles.splice(bi, 1);
                    this.$chatMsgs.scrollTop = this.$chatMsgs.scrollHeight;
                    return;
                }
                if (!mb || !mb.parentNode) liveA.streamBubbles.splice(bi, 1);
            }
        }
        // 终态正文到达前撕掉流式气泡防双份渲染
        this.removeLiveStreamingBubble();
        var meta = m.model_code ? String(m.model_code) : '';
        this.addChatMsg('assistant', m.content, meta);
    };

    /**
     * 节点档案渲染：实例会话为空时，把最近一次 flow run 中本节点的真实对话
     * （运行会话内 node_key 标记的 user 输入/assistant 输出）呈现进面板——
     * 节点正文落在共享 run 会话而不落实例会话，没这层兜底，run 结束后点节点只能看空白。
     * 仅渲染一次（archiveShown）；节点正在执行中（activeFlow）不渲染——实时事件流在场。
     */
    FlowApp.prototype.renderLiveArchive = function () {
        var live = this.chat.live;
        if (!live || live.archiveShown || !this.$chatMsgs) return;
        if (live.activeFlow || live.activeTurn) return;
        var conv = live.archiveConv || [];
        var run = live.archiveRun || null;
        // R346：失败节点档案是用户点进来的第一诉求——error 必须在场即渲染，
        // 不能被「无 conv 无 output」的早退闸挡掉（失败 run 常常两者皆空）。
        var runFailed = run && (run.status === 'failed' || run.status === 'error');
        if (!conv.length && !(run && run.output) && !(runFailed && run.error)) return;
        live.archiveShown = true;
        // 失败头卡：最新失败信息置顶即见（用户点失败节点的核心诉求），
        // 不只埋在状态徽章里。error 全文 + 重试链提示 + 状态。
        var errCard = null;
        if (runFailed && run.error) {
            errCard = el('div', 'af-chat-proc');
            var errLine = el('div', 'af-proc-line err',
                '✘ 节点执行失败 · run#' + (run.run_id || '?') + '（' + fmtRunStatus(run.status) + '）');
            errLine.style.fontWeight = '600';
            errCard.appendChild(errLine);
            var errBody = el('div', 'af-proc-line err');
            errBody.style.whiteSpace = 'pre-wrap';
            errBody.style.wordBreak = 'break-word';
            errBody.textContent = String(run.error);
            errCard.appendChild(errBody);
            // 失败卡片内直接给「续跑」出路（2026-12-11 用户反馈：失败没看到重试）。
            // 与运行记录行的 ⏩ 续跑同一接口（resume-in-place，保留已完成节点）。
            if (run.run_id) {
                var retryBtn = el('button', 'af-btn af-btn--primary', '⏩ 续跑');
                retryBtn.type = 'button';
                retryBtn.style.marginTop = '6px';
                retryBtn.addEventListener('click', function () {
                    retryBtn.disabled = true;
                    apiPost(API + '/resume-run', { run_id: parseInt(run.run_id, 10) }).then(function (res) {
                        retryBtn.disabled = false;
                        if (res && res.success) {
                            notify('续跑已启动：保留已完成节点成果，从失败节点继续');
                        } else {
                            notify((res && res.msg) || '续跑启动失败', 'error');
                        }
                    }).catch(function () {
                        retryBtn.disabled = false;
                        notify('续跑请求失败', 'error');
                    });
                });
                errCard.appendChild(retryBtn);
            }
            // R346：取证账本就地可查——失败节点「工具迭代究竟干了什么」，
            // 不必再钻三层档案。末 40 条倒序（最新在前，失败前的最后动作最相关）。
            // R353：40 条账本平铺会把错误卡撑到 5000+px——错误全文被顶出视口，
            // 用户「看不到会话最后的失败信息」。改为折叠账本：错误卡保持紧凑
            // （错误全文永远一屏内），默认预展末 5 条（失败前的最后动作），
            // 点账本头才展开全部——取证可达性与错误可见性不再互相伤害。
            var tcs = Array.isArray(run.tool_calls) ? run.tool_calls : [];
            if (tcs.length) {
                var shown = tcs.slice().reverse();
                var PREVIEW_N = 5;
                var tcHead = el('div', 'af-proc-line info',
                    '🔧 失败前工具执行账本（' + (run.tool_calls_total || tcs.length) + ' 条' +
                    ((run.tool_calls_total || 0) > tcs.length ? '，以下为末 ' + tcs.length + ' 条' : '') +
                    (shown.length > PREVIEW_N ? '，点击展开全部' : '') + '）');
                tcHead.style.marginTop = '4px';
                tcHead.style.cursor = shown.length > PREVIEW_N ? 'pointer' : '';
                tcHead.style.userSelect = 'none';
                errCard.appendChild(tcHead);
                var tcBody = el('div', 'af-tc-ledger');
                errCard.appendChild(tcBody);
                var renderTcLine = function (tc, hidden) {
                    var line = el('div', 'af-proc-line ' + (tc.ok ? 'info' : 'err'));
                    var toolName = String(tc.tool || 'tool');
                    var statusMark = tc.ok ? '✓' : '✘';
                    var detail = tc.ok ? String(tc.result || '') : String(tc.error || '');
                    if (detail.length > 160) detail = detail.slice(0, 160) + '…';
                    var argsText = String(tc.args || '');
                    if (argsText.length > 90) argsText = argsText.slice(0, 90) + '…';
                    line.textContent = statusMark + ' ' + toolName + (argsText ? ' ' + argsText : '') + (detail ? ' → ' + detail : '');
                    line.style.whiteSpace = 'pre-wrap';
                    line.style.wordBreak = 'break-all';
                    line.style.fontSize = '12px';
                    line.style.opacity = '0.9';
                    if (hidden) line.style.display = 'none';
                    tcBody.appendChild(line);
                    return line;
                };
                var hiddenLines = [];
                shown.forEach(function (tc, idx) {
                    var collapse = shown.length > PREVIEW_N && idx >= PREVIEW_N;
                    var ln = renderTcLine(tc, collapse);
                    if (collapse) hiddenLines.push(ln);
                });
                if (hiddenLines.length) {
                    var expanded = false;
                    tcHead.addEventListener('click', function () {
                        expanded = !expanded;
                        hiddenLines.forEach(function (ln) { ln.style.display = expanded ? '' : 'none'; });
                        tcHead.textContent = '🔧 失败前工具执行账本（' + (run.tool_calls_total || tcs.length) + ' 条' +
                            (expanded ? '，点击收起' : '，点击展开全部') + '）';
                    });
                }
            }
        }
        // 分隔行
        var sep = el('div', 'af-chat-proc');
        sep.appendChild(el('div', 'af-proc-line info',
            '📂 最近流程运行 run#' + (run ? run.run_id : '?') + ' · 本节点对话档案' +
            (run && run.status ? '（' + fmtRunStatus(run.status) + '）' : '')));
        this.$chatMsgs.appendChild(sep);
        var rendered = 0;
        var self = this;
        conv.forEach(function (m) {
            if (!m || !m.content) return;
            // 输出长文截断展示（档案正文上限已由后端 12000 控制，这里再收一档阅读体验）
            var text = String(m.content);
            if (m.role === 'user') {
                self.addChatMsg('user', text, '');
            } else {
                self.addChatMsg('assistant', text, live.roleName || '');
            }
            rendered++;
        });
        // 无标记消息但有终态输出（老 run 兜底）：直接放 output
        if (!rendered && run && run.output) {
            if (run.input_summary) this.addChatMsg('user', String(run.input_summary), '');
            this.addChatMsg('assistant', String(run.output), live.roleName || '');
        }
        // 失败态：档案末尾无正文时补一句输出契约级说明，避免用户以为面板坏了
        if (runFailed && !rendered && !(run && run.output)) {
            this.addChatMsg('system', '本次失败未产出节点正文——下方错误卡即全部失败信息；节点会话与工具过程见「🔍 观察档案 → 异常」。', '');
        }
        // 2026-12-11 用户指定：档案按会话语义加载，最新的在底部 →
        // 失败错误卡（最新事件）放到消息末尾，不再置顶。
        if (errCard) {
            this.$chatMsgs.appendChild(errCard);
        }
        // 统一「最新在底」：打开即滚到底部（会话式阅读），失败态也不例外。
        this.$chatMsgs.scrollTop = this.$chatMsgs.scrollHeight;
    };

    FlowApp.prototype.removeLiveStreamingBubble = function () {
        var live = this.chat.live;
        if (!live) return;
        if (live.streamingEl && live.streamingEl.parentNode) {
            live.streamingEl.parentNode.removeChild(live.streamingEl);
        }
        live.streamingEl = null;
        live.streamingText = '';
        live.thinkEl = null;
        live.thinkBody = null;
        live.thinkText = '';
    };

    /** live 运行状态灯 + 实例 chip 行绘制 */
    FlowApp.prototype.paintLiveBar = function () {
        var live = this.chat.live;
        if (!this.$chatLiveBar) return;
        var isLive = this.chat.mode === 'live' && !!live;
        this.$chatLiveBar.hidden = !isLive;
        if (!isLive) return;
        var self = this;
        // R354 会话手风琴：后端下发 sessions_list 时按「一行一会话」渲染——
        // 行内可见 名称/消息计数/工作状态/最后输出摘要，点击行=切入该会话实时交互。
        // 无清单数据（老后端）回退原 chip 选择器。
        var list = Array.isArray(live.sessionsList) ? live.sessionsList : null;
        if (this.$chatLiveChips) {
            this.$chatLiveChips.innerHTML = '';
            if (list && list.length) {
                var head = el('div', 'af-sesslist-head',
                    '会话 ' + list.length + ' 个' + (live.roleName ? ' · ' + live.roleName : ''));
                this.$chatLiveChips.appendChild(head);
                list.forEach(function (s) {
                    var isActive = s.agent_code === live.agentCode;
                    var row = el('div', 'af-sessrow' + (isActive ? ' active' : '') + (s.run_failed ? ' failed' : ''));
                    row.dataset.agentCode = s.agent_code;
                    // 行首：状态灯 + 名称（leader 标记）+ 消息计数徽章
                    var statusMap = {
                        working: ['●', 'working', '执行中'],
                        failed: ['✘', 'failed', '失败'],
                        idle: ['○', 'idle', '空闲'],
                        empty: ['·', 'empty', '无会话']
                    };
                    var st = statusMap[s.work_status] || statusMap.empty;
                    var line1 = el('div', 'af-sessrow-l1');
                    line1.appendChild(el('span', 'af-sessrow-dot ' + st[1], st[0]));
                    line1.appendChild(el('span', 'af-sessrow-name',
                        (s.is_leader ? '★ ' : '') + (s.label || s.agent_code)));
                    var badges = el('span', 'af-sessrow-badges');
                    if (s.msg_count > 0) badges.appendChild(el('span', 'af-sessrow-count', '💬 ' + s.msg_count));
                    badges.appendChild(el('span', 'af-sessrow-status ' + st[1], st[2]));
                    if (isActive) badges.appendChild(el('span', 'af-sessrow-here', '▾ 当前'));
                    line1.appendChild(badges);
                    row.appendChild(line1);
                    // 行二：最后输出摘要（列表态可见在做什么，不必展开）
                    var lastTxt = s.run_failed
                        ? ('✘ run#' + (s.fail_run_id || '?') + ' ' + (s.fail_error || ''))
                        : (s.last_text || (s.work_status === 'empty' ? '还没有会话记录' : ''));
                    if (lastTxt) {
                        var line2 = el('div', 'af-sessrow-l2' + (s.run_failed ? ' err' : ''), lastTxt);
                        line2.title = lastTxt;
                        row.appendChild(line2);
                    }
                    // 点击行：非当前会话则切入（手风琴展开=实时交互）；当前会话行不再重载
                    if (!isActive) {
                        row.style.cursor = 'pointer';
                        row.title = '点击进入 ' + (s.label || s.agent_code) + ' 的会话（实时交互）';
                        row.addEventListener('click', function () {
                            self.openNodeLive(live.nodeKey, s.agent_code);
                        });
                    } else {
                        row.title = '当前正在查看的会话';
                    }
                    self.$chatLiveChips.appendChild(row);
                });
            } else {
                // 回退：chip 选择器（老后端无 sessions_list）
                (live.agents || []).forEach(function (a) {
                    var chip = el('button', 'af-livechip' + (a.code === live.agentCode ? ' active' : ''),
                        (a.is_leader ? '★ ' : '') + (a.label || a.code));
                    chip.type = 'button';
                    chip.title = (a.is_leader ? '牵头实例' : '插件实例') + '：' + a.code + (live.agents.length > 1 ? '（点击切换视角）' : '');
                    if (live.agents.length > 1 && a.code !== live.agentCode) {
                        chip.addEventListener('click', function () {
                            self.openNodeLive(live.nodeKey, a.code);
                        });
                    } else {
                        chip.disabled = live.agents.length <= 1;
                    }
                    self.$chatLiveChips.appendChild(chip);
                });
            }
        }
        this.paintLiveStatus();
    };

    FlowApp.prototype.paintLiveStatus = function () {
        var live = this.chat.live;
        if (!this.$chatLiveStatus || !live) return;
        var parts = [];
        if (live.activeTurn) parts.push('● 会话回合进行中');
        if (live.activeFlow) parts.push('● 流程节点执行中 run#' + live.activeFlow.run_id);
        if (!parts.length) {
            // 空闲态常显：用户一眼知道「此刻没有在跑」，而不是一行空白猜测
            // 身份翻牌：label（中文名）优先于 role_ 机器码；无 label 剥前缀兜底
            var idleAgent = '';
            if (live.agentCode) {
                idleAgent = live.agentCode;
                (live.agents || []).forEach(function (a) { if (a.code === live.agentCode && a.label) idleAgent = a.label; });
                if (idleAgent === live.agentCode) idleAgent = String(idleAgent).replace(/^role_/, '');
            }
            this.$chatLiveStatus.textContent = '○ 空闲（实例' + (idleAgent ? ' ' + idleAgent : '') + '）';
            this.$chatLiveStatus.dataset.on = 'idle';
            return;
        }
        this.$chatLiveStatus.textContent = parts.join(' · ');
        this.$chatLiveStatus.dataset.on = '1';
    };

    FlowApp.prototype.stopLivePoll = function () {
        if (this._liveTimer) {
            clearInterval(this._liveTimer);
            this._liveTimer = null;
        }
        this.chat.live = null;
    };

    /** live 主轮询（2s/tick）：消息增量 + chat_turn 事件 + flow run 事件 + 活动探测 */
    FlowApp.prototype.startLivePoll = function () {
        var self = this;
        if (this._liveTimer) clearInterval(this._liveTimer);
        this._liveTimer = setInterval(function () { self.liveTick(); }, 2000);
    };

    FlowApp.prototype.liveTick = function () {
        var self = this;
        var live = this.chat.live;
        if (!live || this.chat.mode !== 'live' || !this.chat.sessionId) {
            if (this._liveTimer) { clearInterval(this._liveTimer); this._liveTimer = null; }
            return;
        }
        if (document.visibilityState === 'hidden') return;
        var sid = this.chat.sessionId;

        // 1) 消息增量（实例会话：队列/引导语/回合终态正文/工具消息全部经此收口）
        apiGet(CHAT_API + '/history?session_id=' + sid + '&limit=50&after_id=' + (live.histWater || 0)).then(function (res) {
            if (!self.chat.live || self.chat.sessionId !== sid) return;
            if (!res || !res.success || !res.data) return;
            var msgs = res.data.messages || [];
            var water = self.chat.live.histWater || 0;
            msgs.forEach(function (m) {
                self.renderLiveMessage(m);
                var mid = parseInt(m.message_id, 10) || 0;
                if (mid > water) water = mid;
            });
            if (self.chat.live) self.chat.live.histWater = water;
        });

        // 2) chat_turn 事件增量（正在进行的实例回合：思考/工具/正文过程实时渲染）
        //    用户自己发送中的回合走 SSE——跳过避免双份渲染
        if (live.activeTurn && live.activeTurn.task_id && !this.chat.busy) {
            (function (taskId) {
                apiGet(API + '/task-events?task_id=' + encodeURIComponent(taskId) + '&after_seq=' + (live.turnSeq || 0) + '&limit=200').then(function (res) {
                    if (!self.chat.live || self.chat.sessionId !== sid) return;
                    if (!res || !res.success || !res.data) return;
                    self.consumeLiveEvents(res.data, 'turn');
                    // 任务终态 → 清除标记进入重新探测
                    var st = String(res.data.status || '');
                    if (['completed', 'failed', 'cancelled', 'expired', 'recovery_unsafe', 'event_backlog_limit'].indexOf(st) >= 0) {
                        if (self.chat.live) {
                            self.chat.live.activeTurn = null;
                            self.chat.live.discoverIn = 1;
                            self.paintLiveStatus();
                        }
                    }
                });
            })(live.activeTurn.task_id);
        }

        // 3) flow run 事件增量（本节点正在执行的流程输出——服务端 SQL 按 node_key 过滤，
        //    否则前序节点万级事件积压会让游标几十轮轮询都爬不到本节点，面板长期空屏）
        if (live.activeFlow && live.activeFlow.task_id) {
            (function (taskId) {
                apiGet(API + '/task-events?task_id=' + encodeURIComponent(taskId) + '&after_seq=' + (live.flowSeq || 0) +
                    '&limit=200&node_key=' + encodeURIComponent(live.nodeKey)).then(function (res) {
                    if (!self.chat.live || self.chat.sessionId !== sid) return;
                    if (!res || !res.success || !res.data) return;
                    // 追水跳进：中游点开节点时积压过深（>800 seq），直接跳到尾部附近——
                    // 实时体验优先于完整回放，完整档案由 latest_node_run/conversation 兜底
                    var latestSeq = parseInt(res.data.latest_seq, 10) || 0;
                    if (latestSeq - (live.flowSeq || 0) > 800) {
                        live.flowSeq = Math.max(0, latestSeq - 400);
                        res.data.events = [];
                    }
                    self.consumeLiveEvents(res.data, 'flow');
                    var st = String(res.data.status || '');
                    if (['completed', 'failed', 'cancelled', 'expired', 'recovery_unsafe', 'event_backlog_limit'].indexOf(st) >= 0) {
                        if (self.chat.live) {
                            self.chat.live.activeFlow = null;
                            self.chat.live.discoverIn = 1;
                            self.paintLiveStatus();
                        }
                    }
                });
            })(live.activeFlow.task_id);
        }

        // 4) 无活动时的活动探测：新回合/新 run 启动后 ≤12s 内发现并接入
        if (!live.activeTurn && !live.activeFlow) {
            live.discoverIn = (live.discoverIn || 0) - 1;
            if (live.discoverIn <= 0) {
                live.discoverIn = 6;
                apiGet(API + '/node-live?flow_id=' + this.flowId + '&node_key=' + encodeURIComponent(live.nodeKey) +
                    '&agent_code=' + encodeURIComponent(live.agentCode)).then(function (res) {
                    if (!self.chat.live || self.chat.sessionId !== sid) return;
                    if (!res || !res.success || !res.data) return;
                    var d = res.data;
                    if (self.chat.live) {
                        if (d.active_turn && !self.chat.live.activeTurn
                            && String(d.active_turn.task_id) !== String(self.chat.live.mineTaskId || '')) {
                            self.chat.live.activeTurn = d.active_turn;
                            self.chat.live.turnSeq = 0;
                        }
                        if (d.active_flow && !self.chat.live.activeFlow) {
                            self.chat.live.activeFlow = d.active_flow;
                            self.chat.live.flowSeq = 0;
                        }
                        // R354：探测刷新会话清单行状态（执行中/空闲/失败灯与最后输出
                        // 摘要准实时）——只重画行不重开会话，零打扰
                        if (Array.isArray(d.sessions_list) && d.sessions_list.length) {
                            self.chat.live.sessionsList = d.sessions_list;
                            self.paintLiveBar();
                        }
                        self.paintLiveStatus();
                    }
                });
            }
        }
    };

    /** live 事件消费：turn=实例回合事件直用；flow=node_ 前缀事件按本节点过滤后映射 */
    FlowApp.prototype.consumeLiveEvents = function (data, source) {
        var live = this.chat.live;
        if (!live || !data) return;
        var events = data.events || [];
        var self = this;
        events.forEach(function (ev) {
            var name = String(ev.event || '');
            var payload = ev.data && typeof ev.data === 'object' ? ev.data : {};
            var seq = parseInt(ev.seq, 10) || 0;
            if (source === 'flow') {
                // flow run 事件：只关心 node_ 前缀且属于本节点的
                if (name.indexOf('node_') !== 0) {
                    if (seq > live.flowSeq) live.flowSeq = seq;
                    return;
                }
                var evNodeKey = String(payload.node_key || '');
                if (evNodeKey !== live.nodeKey) {
                    if (seq > live.flowSeq) live.flowSeq = seq;
                    return;
                }
                name = name.slice(5); // node_chunk → chunk
            }
            self.renderLiveEvent(name, payload);
            if (source === 'flow') {
                if (seq > live.flowSeq) live.flowSeq = seq;
            } else {
                if (seq > live.turnSeq) live.turnSeq = seq;
            }
        });
    };

    /** 单事件渲染：与 sendChat SSE 处理同一视觉语言（proc 过程行 + 流式气泡） */
    FlowApp.prototype.renderLiveEvent = function (name, p) {
        var live = this.chat.live;
        if (!live || !this.$chatMsgs) return;
        p = p || {};
        var self = this;
        var scroll = function () { self.stickChatScroll(); };
        var ensureProc = function () {
            var proc = self.$chatMsgs.querySelector('.af-chat-proc-live');
            if (!proc) {
                proc = el('div', 'af-chat-proc af-chat-proc-live');
                self.$chatMsgs.appendChild(proc);
            }
            return proc;
        };
        var procLine = function (cls, text) {
            if (!text) return;
            var line = el('div', 'af-proc-line ' + (cls || 'info'), text);
            ensureProc().appendChild(line);
            scroll();
        };
        switch (name) {
            case 'chunk': {
                var piece = p.chunk || p.content || '';
                if (!piece) return;
                if (!live.streamingEl) {
                    live.streamingEl = el('div', 'af-chat-msg assistant streaming');
                    this.$chatMsgs.appendChild(live.streamingEl);
                }
                live.streamingText += piece;
                live.streamingEl.textContent = live.streamingText;
                scroll();
                return;
            }
            case 'thinking': {
                var tp = p.content || p.chunk || '';
                if (!tp) return;
                if (!live.thinkEl) {
                    var tb = this.thinkBlock();
                    live.thinkEl = tb.wrap;
                    live.thinkBody = tb.body;
                    ensureProc().appendChild(live.thinkEl);
                }
                live.thinkText += tp;
                live.thinkBody.textContent = live.thinkText.length > 4000 ? live.thinkText.slice(-4000) : live.thinkText;
                scroll();
                return;
            }
            case 'content_replace': {
                // 终态替换：流式气泡换全文（校验回路改写过的正文）
                if (p.content) {
                    if (!live.streamingEl) {
                        live.streamingEl = el('div', 'af-chat-msg assistant');
                        this.$chatMsgs.appendChild(live.streamingEl);
                    }
                    live.streamingEl.classList.remove('streaming');
                    live.streamingEl.textContent = String(p.content);
                    live.streamingText = String(p.content);
                    scroll();
                }
                return;
            }
            case 'llm_retry': procLine('info', runProcText('llm_retry', p)); return;
            case 'tool_call': procLine('tool', runProcText('tool_call', p)); return;
            case 'tool_request': procLine('tool', runProcText('tool_request', p)); return;
            case 'tool_result': {
                var ok = p.success !== false;
                procLine(ok ? 'ok' : 'err', runProcText('tool_result', p));
                return;
            }
            case 'agent_info': procLine('info', runProcText('agent_info', p)); return;
            case 'iteration': procLine('info', runProcText('iteration', p)); return;
            case 'agent_status': procLine('info', runProcText('agent_status', p)); return;
            case 'team_dispatch': procLine('info', runProcText('team_dispatch', p)); return;
            case 'goal_round': procLine('info', runProcText('goal_round', p)); return;
            case 'approval_request': procLine('info', runProcText('approval_request', p)); return;
            case 'approval_result': procLine('info', runProcText('approval_result', p)); return;
            case 'mention_reply': {
                var who = [p.role_name, p.agent_code].filter(Boolean).join(' · ');
                if (p.text) this.addChatMsg('assistant', String(p.text), who || 'agent');
                return;
            }
            case 'attempt_reset': {
                // 重试重置：流式面作废，新一轮重新渲染
                this.removeLiveStreamingBubble();
                var staleProc = this.$chatMsgs.querySelector('.af-chat-proc-live');
                if (staleProc && staleProc.parentNode) staleProc.parentNode.removeChild(staleProc);
                procLine('info', '↻ 回合重试');
                return;
            }
            case 'recovery_unsafe': procLine('err', '⚠ 回合中断且结果不确定，请人工确认'); return;
            case 'event_backlog_limit': procLine('err', '⚠ 事件积压超限，过程展示可能不完整'); return;
            case 'start': {
                // node_start（flow）：节点回合开始——清上一轮流式面， proc 容器重开
                this.removeLiveStreamingBubble();
                procLine('info', '▶ 节点开始执行');
                return;
            }
            case 'retry': {
                procLine('info', '↻ 节点重试 第' + (p.attempt || '?') + '次' + (p.error ? '：' + String(p.error).slice(0, 80) : ''));
                return;
            }
            case 'error': {
                // node_error（flow）：节点失败——流式面定型为终态，正文以 history 增量为准
                if (live.streamingEl) live.streamingEl.classList.remove('streaming');
                procLine('err', '✗ 节点失败：' + String(p.error || '').slice(0, 120));
                return;
            }
            case 'completed': case 'done': case 'failed': case 'cancelled': case 'expired': {
                // 终态：流式气泡定型（终态正文由 history 增量补一份正式气泡，
                // renderLiveMessage 会撕掉这个流式气泡防双份）
                if (live.streamingEl) live.streamingEl.classList.remove('streaming');
                if (name === 'done') {
                    procLine('ok', '✓ 节点执行完成');
                    // flow 节点正文不落实例会话——node_done 截断输出就地定型气泡，
                    // 否则节点产物只能从观察抽屉翻，与「实时对话」语义不符
                    if (p.output) {
                        var outText = String(p.output);
                        if (live.streamingEl && live.streamingEl.parentNode
                            && String(live.streamingEl.textContent || '') === outText) {
                            // 流式气泡已全量呈现同文——无需再叠
                        } else {
                            if (live.streamingEl && live.streamingEl.parentNode) {
                                live.streamingEl.parentNode.removeChild(live.streamingEl);
                            }
                            live.streamingEl = null;
                            live.streamingText = '';
                            this.addChatMsg('assistant', outText, live.roleName || '');
                        }
                    }
                }
                if (name === 'failed') procLine('err', '✗ 回合失败：' + (failureText(p) || '未知错误'));
                return;
            }
        }
    };

    FlowApp.prototype.openChat = function () {
        if (!this.$chat) return;
        this.setChatPanelState('expanded');
        var modeLabel = CHAT_MODE_LABEL[this.chat.mode] || '会话';
        var nodeSuffix = (this.chat.nodeLabel && this.chat.nodeKey)
            ? ' · ' + this.chat.nodeLabel : '';
        if (this.$chatTitle) this.$chatTitle.textContent = modeLabel + nodeSuffix + ' · ' + (this.$name.value || '流程');
        if (this.$chatMode) {
            this.$chatMode.textContent = modeLabel + (this.chat.nodeLabel ? '：' + this.chat.nodeLabel : '');
            this.$chatMode.dataset.m = this.chat.mode || '';
        }
        var baseHint = CHAT_MODE_HINT[this.chat.mode] || '';
        if (this.chat.nodeLabel && this.chat.nodeKey) {
            baseHint = '当前节点：' + this.chat.nodeLabel + '（' + this.chat.nodeKey + '）。' + baseHint;
        }
        if (this.chat.agentLabel) {
            baseHint = '执行智能体：' + this.chat.agentLabel + '。' + baseHint;
        }
        if (this.$chatHint) this.$chatHint.textContent = baseHint;
        this.paintChatInputPlaceholder();
        // live 模式提示行不需要长文案（实例 chip 行已承载身份信息）
        if (this.chat.mode === 'live' && this.$chatHint) this.$chatHint.textContent = '';
        // 动作模式无会话：隐藏「会话工作台」入口；派单不使用模型选择，隐藏模型栏
        if (this.$chatWorkbench) this.$chatWorkbench.style.display = this.chat.sessionId ? '' : 'none';
        if (this.$chatModelBar) this.$chatModelBar.style.display = this.chat.mode === 'dispatch' ? 'none' : '';
        this.fillChatModelSelect();
        this.paintChatTabs();
        this.paintLiveBar();
        this.startVersionPoll();
        if (this.$chatInput) this.$chatInput.focus();
    };

    /* closeChat 语义变更：从「关闭抽屉」改为「折叠为窄条」 */
    FlowApp.prototype.closeChat = function () {
        this.setChatPanelState('collapsed');
    };

    /** input placeholder 按当前 mode 同步 —— 独立函数供 init/openChat/switchChatMode 多处复用 */
    FlowApp.prototype.paintChatInputPlaceholder = function () {
        if (!this.$chatInput) return;
        // assist 无节点时由 switchChatMode 覆写「请先点击画布上的节点」——此时不覆盖
        if ((this.chat.mode === 'assist' || this.chat.mode === 'task') && !this.chat.nodeKey) {
            this.$chatInput.placeholder = '先双击节点卡展开，点「🧭 助手」或「📋 派单」绑定节点';
            return;
        }
        this.$chatInput.placeholder =
            this.chat.mode === 'live' ? '给该实例发消息（实时会话）…'
            : this.chat.mode === 'task' ? '给角色助手发消息或布置任务…'
            : this.chat.mode === 'dispatch' ? '输入要派发的任务需求…'
            : this.chat.mode === 'optimize' ? '输入优化要求，留空发送 = 全面优化…'
            : this.chat.mode === 'build' ? '描述你想要的流程…'
            : '描述你想要的改动…';
    };

    /** 高亮当前会话绑定的画布节点；面板非 hidden 且 nodeKey 存在时高亮。 */
    FlowApp.prototype.paintChatBoundNode = function () {
        var state = this.getChatPanelState();
        var visible = state === 'expanded' || state === 'collapsed';
        var boundKey = visible ? (this.chat.nodeKey || '') : '';
        var cards = document.querySelectorAll('.af-nodebox[data-key]');
        for (var i = 0; i < cards.length; i++) {
            var on = boundKey !== '' && cards[i].dataset.key === boundKey;
            cards[i].classList.toggle('is-chatbound', on);
        }
    };

    /** 初始化聊天面板事件：折叠/展开/召出/Tab 切换/context 行/resizer */
    FlowApp.prototype.initChatPanel = function () {
        var self = this;
        // 关闭按钮（语义 = 折叠为窄条）
        if (this.$chatClose) {
            this.$chatClose.addEventListener('click', function (e) {
                e.stopPropagation();
                self.setChatPanelState('collapsed');
            });
        }
        // 折叠窄条点击展开
        if (this.$chatCollapsedBar) {
            this.$chatCollapsedBar.addEventListener('click', function (e) {
                e.stopPropagation();
                self.setChatPanelState('expanded');
            });
            // 窄条里的三个 tab 图标：展开并直达对应模式（复用 tab 的节点绑定逻辑）
            this.$chatCollapsedBar.querySelectorAll('[data-collapsed-mode]').forEach(function (btn) {
                btn.addEventListener('click', function (e) {
                    e.stopPropagation();
                    var mode = btn.getAttribute('data-collapsed-mode') || 'build';
                    self.setChatPanelState('expanded');
                    var tab = self.$chatTabs ? self.$chatTabs.querySelector('.af-chat-tab[data-mode="' + mode + '"]') : null;
                    if (tab && !tab.disabled) {
                        tab.click();
                    } else {
                        self.switchChatMode(mode === 'build' ? 'build' : mode, {});
                    }
                });
            });
        }
        if (this.$chatExpandBtn) {
            this.$chatExpandBtn.addEventListener('click', function (e) {
                e.stopPropagation();
                self.setChatPanelState('expanded');
            });
        }
        // 移动召出按钮
        if (this.$chatInvoke) {
            this.$chatInvoke.addEventListener('click', function (e) {
                e.stopPropagation();
                self.setChatPanelState('expanded');
            });
        }
        // mode Tab 切换
        if (this.$chatTabs) {
            this.$chatTabs.addEventListener('click', function (e) {
                var tab = e.target.closest('.af-chat-tab');
                if (!tab || tab.disabled) return;
                var mode = tab.dataset.mode;
                if (!mode) return;
                // 切回 build 不需要节点
                if (mode === 'build') {
                    self.switchChatMode('build', {});
                } else if (self.chat.nodeKey) {
                    self.switchChatMode(mode, { nodeKey: self.chat.nodeKey });
                } else if ((self.nodes || []).length > 0) {
                    // BUG-310（R188 实测立法）：assist/task 未绑节点手点 tab 时——
                    // 单节点画布自动绑定唯一节点直达（意图明确度 ~100%，省掉
                    // 「展开节点→找小按钮」四步迷宫）；多节点画布也要完成视觉
                    // 切 tab + 禁用输入 + 引导——点了 tab 却停在 build 态是双重哑弹。
                    var nodeArr = self.nodes || [];
                    var keyed = nodeArr.filter(function (n) { return n.node_key; });
                    if (nodeArr.length === 1 && keyed.length === 1) {
                        self.switchChatMode(mode, { nodeKey: keyed[0].node_key });
                    } else {
                        // BUG-23（2026-11-28 实测立法）：哑点击零反馈用户以为坏了——
                        // 视觉切 tab + 系统行提示下一步动作。
                        self.switchChatMode(mode, {});
                        self.addChatMsg('system', mode === 'assist'
                            ? '节点助手需要先绑定节点：双击画布上的节点卡展开，再点卡内的「🧭 助手」按钮。'
                            : '派单需要先绑定节点：双击画布上的节点卡展开，再点卡内的「📋 派单」按钮。');
                        if (self.$chatMsgs) self.$chatMsgs.scrollTop = self.$chatMsgs.scrollHeight;
                    }
                }
            });
        }
        // context 行：点击节点名 → 画布滚动定位 + flash
        if (this.$chatContextName) {
            this.$chatContextName.addEventListener('click', function (e) {
                e.stopPropagation();
                if (!self.chat.nodeKey) return;
                var card = document.querySelector('.af-nodebox[data-key="' + self.chat.nodeKey + '"]');
                if (card && card.scrollIntoView) {
                    card.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'center' });
                    card.classList.remove('af-node-flash');
                    void card.offsetWidth;
                    card.classList.add('af-node-flash');
                    setTimeout(function () { card.classList.remove('af-node-flash'); }, 1200);
                }
            });
        }
        // context 清除按钮：解除节点绑定 → 回到 build
        if (this.$chatContextClear) {
            this.$chatContextClear.addEventListener('click', function (e) {
                e.stopPropagation();
                self.chat.nodeKey = '';
                self.chat.nodeLabel = '';
                self.paintChatTabs();
                self.paintChatBoundNode();
            });
        }
        // resizer 拖拽
        if (this.$chatResizer) {
            var startX = 0, startW = 0;
            var dragging = false;
            var onMove = function (e) {
                if (!dragging) return;
                var dx = startX - e.clientX;
                var w = Math.max(320, Math.min(560, startW + dx));
                document.documentElement.style.setProperty('--af-chat-w', w + 'px');
                if (self.$app) self.$app.style.setProperty('--af-chat-w', w + 'px');
            };
            var onEnd = function () {
                if (!dragging) return;
                dragging = false;
                self.$chatResizer.classList.remove('dragging');
                if (self.$app) self.$app.classList.remove('af-resizing');
                window.removeEventListener('pointermove', onMove);
                window.removeEventListener('pointerup', onEnd);
                window.removeEventListener('pointercancel', onEnd);
                var finalW = parseInt(getComputedStyle(self.$chat).width, 10) || 380;
                try { window.localStorage.setItem('afChatW', String(finalW)); } catch (e) {}
            };
            this.$chatResizer.addEventListener('pointerdown', function (e) {
                if (e.button !== 0) return;
                e.stopPropagation();
                e.preventDefault();
                startX = e.clientX;
                startW = parseInt(getComputedStyle(self.$chat).width, 10) || 380;
                dragging = true;
                self.$chatResizer.classList.add('dragging');
                if (self.$app) self.$app.classList.add('af-resizing');
                window.addEventListener('pointermove', onMove);
                window.addEventListener('pointerup', onEnd);
                window.addEventListener('pointercancel', onEnd);
            });
        }
        // 应用初始宽度（localStorage 恢复）
        if (this._chatWidth && this.$app) {
            this.$app.style.setProperty('--af-chat-w', this._chatWidth + 'px');
        }
        // 应用初始三态：移动端默认 hidden，768-1023 默认 collapsed，桌面默认 expanded。
        // 仅当用户 localStorage 显式存了 'expanded'/'collapsed' 时才覆盖断点默认值——
        // constructor 的 chatPanelState='expanded' 是初始化占位，不能当作"用户偏好"（UC-E1/E4 修复）。
        var vw = window.innerWidth || 1280;
        var isMobile = window.matchMedia && window.matchMedia('(max-width: 767px)').matches;
        var isTablet = window.matchMedia && window.matchMedia('(min-width: 768px) and (max-width: 1023px)').matches;
        var initState;
        if (isMobile || vw < 768) {
            // 移动端恒 hidden（用户偏好不覆盖——移动只能 hidden/expanded-by-invoke 二态）
            initState = 'hidden';
        } else if (isTablet || (vw >= 768 && vw < 1024)) {
            // 平板默认 collapsed；仅当用户显式 localStorage='expanded' 才尊重
            initState = (this._userPanelChoice === 'expanded') ? 'expanded' : 'collapsed';
        } else {
            // 桌面默认 expanded；用户显式 localStorage='collapsed' 才折叠
            initState = (this._userPanelChoice === 'collapsed') ? 'collapsed' : 'expanded';
        }
        this.setChatPanelState(initState);
        // 初始化默认 mode = build + 重绘 Tab 高亮 / context / once / input placeholder（UC-B2 修复：
        // 此前 reload 后 chat.mode 为空字符串，paintChatTabs 又从未在 init 跑过 → 3 Tab 全不 active +
        // placeholder 退化为 fallback 文案「描述你想要的改动…」非 build 文案）
        if (!this.chat.mode) this.chat.mode = 'build';
        this.paintChatTabs();
        this.paintChatInputPlaceholder();
        // BUG-22：boot 即播空态引导——用户第一次打开面板就看到能干什么，
        // 不必等首次创建会话（原先 loadChatHistory 才播种=永远看不到）
        this.seedChatEmptyGuide();
        // 观察抽屉关闭按钮
        if (this.$inspectClose) {
            this.$inspectClose.addEventListener('click', function () { self.closeNodeInspect(); });
        }
        if (this.$inspectBackdrop) {
            this.$inspectBackdrop.addEventListener('click', function () { self.closeNodeInspect(); });
        }
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') self.closeNodeInspect();
        });
        // 观察抽屉 Tab
        if (this.$inspect) {
            this.$inspect.querySelectorAll('.af-inspect-tab').forEach(function (tab) {
                tab.addEventListener('click', function (e) {
                    e.stopPropagation();
                    var t = tab.dataset.tab;
                    if (t) self.switchInspectTab(t);
                });
            });
        }
        // 底部快捷操作
        if (this.$inspectActionChat) {
            this.$inspectActionChat.addEventListener('click', function (e) {
                e.stopPropagation();
                var node = null;
                (self.nodes || []).forEach(function (n) { if (n.node_key === self.inspect.nodeKey) node = n; });
                if (!node) return;
                self.closeNodeInspect();
                self.openNodeChatPicker(node, e);
            });
        }
        if (this.$inspectActionAssist) {
            this.$inspectActionAssist.addEventListener('click', function (e) {
                e.stopPropagation();
                var node = null;
                (self.nodes || []).forEach(function (n) { if (n.node_key === self.inspect.nodeKey) node = n; });
                if (!node) return;
                self.closeNodeInspect();
                self.openNodeAssist(node);
            });
        }
        // 点击空白画布关闭观察抽屉
        if (this.$stage) {
            this.$stage.addEventListener('click', function (e) {
                if (!self.$inspect || !self.$inspect.classList.contains('open')) return;
                // 点空白（非节点卡内）关闭
                if (!e.target.closest('.af-nodebox') && !e.target.closest('.af-node-inspect')) {
                    self.closeNodeInspect();
                }
            });
        }
    };

    /* ================= 节点观察抽屉 ================= */

    FlowApp.prototype.openNodeInspect = function (nodeKey) {
        if (!this.$inspect || !nodeKey) return;
        var self = this;
        this.inspect.nodeKey = nodeKey;
        this.inspect.tab = 'exec';
        // 重置 tab 高亮为「执行」
        this.$inspect.querySelectorAll('.af-inspect-tab').forEach(function (t) {
            t.classList.toggle('active', t.dataset.tab === 'exec');
        });
        // 头部填充
        var node = null, idx = -1;
        (this.nodes || []).forEach(function (n, i) { if (n.node_key === nodeKey) { node = n; idx = i; } });
        if (!node) return;
        var avatarMeta = this.nodeAvatarFor(node);
        if (this.$inspectAvatar) {
            if (avatarMeta.kind === 'img') {
                this.$inspectAvatar.innerHTML = '';
                var img = document.createElement('img');
                img.src = avatarMeta.value;
                img.alt = '';
                this.$inspectAvatar.appendChild(img);
            } else {
                this.$inspectAvatar.textContent = avatarMeta.value;
            }
        }
        if (this.$inspectTitle) {
            this.$inspectTitle.textContent = this.nodeTitle(node, idx);
        }
        if (this.$inspectSubtitle) {
            var roleObj = null;
            (this.roles || []).forEach(function (r) { if (r.role_id === node.role_id) roleObj = r; });
            var parts = [];
            if (roleObj) parts.push(roleObj.name);
            if (node.model_code) parts.push(node.model_code);
            var badgeSt = this.deriveNodeBadge(nodeKey);
            parts.push('● ' + badgeSt.text);
            this.$inspectSubtitle.textContent = parts.join(' · ') || '节点';
        }
        // 滑出
        this.$inspect.classList.add('open');
        // 移动/平板（≤1023px）显示遮罩
        if ((window.innerWidth || 1280) <= 1023 && this.$inspectBackdrop) {
            this.$inspectBackdrop.classList.add('show');
        }
        // 拉取数据
        this.loadInspectData(nodeKey);
    };

    FlowApp.prototype.closeNodeInspect = function () {
        if (this.$inspect) this.$inspect.classList.remove('open');
        if (this.$inspectBackdrop) this.$inspectBackdrop.classList.remove('show');
        this.inspect.nodeKey = '';
    };

    FlowApp.prototype.switchInspectTab = function (tab) {
        if (!this.$inspect) return;
        this.inspect.tab = tab;
        this.$inspect.querySelectorAll('.af-inspect-tab').forEach(function (t) {
            t.classList.toggle('active', t.dataset.tab === tab);
        });
        this.renderInspectList();
    };

    /* 拉取数据：sessions/deliverables/runs 全部按 node_key 客户端过滤 */
    /* 观察抽屉数据装载（三 tab：执行 exec / 产物 deliverables / 异常 errors）：
       执行 = node-runs API（服务端聚合该节点历次执行，取代前端 N+1 懒加载）+ 节点任务会话；
       异常 = node-errors API（四类成因统一时间线）。 */
    FlowApp.prototype.loadInspectData = function (nodeKey) {
        var self = this;
        var fid = this.flowId || 0;
        if (!fid) {
            this.renderInspectList();
            return;
        }
        // 执行：节点历次执行记录（含 agent/model/error/retry/run 状态）
        apiGet(API + '/node-runs?flow_id=' + fid + '&node_key=' + encodeURIComponent(nodeKey)).then(function (res) {
            var list = (res && res.data && res.data.node_runs) || [];
            self.inspect.nodeRuns = list;
            self._refreshExecCount();
            self.renderInspectList();
        }).catch(function () {
            self.inspect.nodeRuns = [];
            self._refreshExecCount();
        });
        // 节点会话（kind=run 的运行共享会话建 run_id→session_id 映射供 transcript 下钻；
        // kind=task 的派单/助手会话挂执行 tab 组尾）
        apiGet(API + '/node-sessions?flow_id=' + fid + '&node_key=' + encodeURIComponent(nodeKey)).then(function (res) {
            var all = (res && res.data && res.data.sessions) || [];
            var runSessMap = {};
            var tasks = [];
            all.forEach(function (s) {
                if (s.kind === 'run') {
                    var frid = parseInt(s.flow_run_id, 10) || 0;
                    if (frid > 0) runSessMap[frid] = parseInt(s.session_id, 10) || 0;
                } else {
                    tasks.push(s);
                }
            });
            self.inspect.runSessionMap = runSessMap;
            self.inspect.sessions = tasks;
            self._refreshExecCount();
            self.renderInspectList();
        }).catch(function () {
            self.inspect.runSessionMap = {};
            self.inspect.sessions = [];
            self._refreshExecCount();
        });
        // 产物（digest 含 node_key —— 客户端过滤即可）
        apiGet(API + '/deliverables?flow_id=' + fid + '&limit=100').then(function (res) {
            var items = (res && res.data && res.data.deliverables) || [];
            var filtered = items.filter(function (d) { return String(d.node_key || '') === String(nodeKey); });
            self.inspect.deliverables = filtered.slice(0, 20);
            if (self.$inspectCountDlv) self.$inspectCountDlv.textContent = '(' + filtered.length + ')';
            self.renderInspectList();
        }).catch(function () {
            self.inspect.deliverables = [];
            if (self.$inspectCountDlv) self.$inspectCountDlv.textContent = '(0)';
        });
        // 异常：统一时间线（node_failed/node_retry/llm_retry/llm_failover/filelock）
        apiGet(API + '/node-errors?flow_id=' + fid + '&node_key=' + encodeURIComponent(nodeKey)).then(function (res) {
            var items = (res && res.data && res.data.items) || [];
            self.inspect.errors = items;
            if (self.$inspectCountErr) self.$inspectCountErr.textContent = '(' + items.length + ')';
            self.renderInspectList();
        }).catch(function () {
            self.inspect.errors = [];
            if (self.$inspectCountErr) self.$inspectCountErr.textContent = '(0)';
        });
    };

    FlowApp.prototype._refreshExecCount = function () {
        if (!this.$inspectCountExec) return;
        var n = (this.inspect.nodeRuns || []).length + (this.inspect.sessions || []).length;
        this.$inspectCountExec.textContent = '(' + n + ')';
    };

    /* 内联 transcript（智能体接替工作明细）：filterNodeKey 非空时按 meta_json.node_key 过滤
       （运行共享会话含全节点消息，只保留本节点的；过滤落空回退全量，防误伤旧数据） */
    FlowApp.prototype._expandTranscript = function (box, sessionId, filterNodeKey) {
        apiGet(CHAT_API + '/history?session_id=' + sessionId + '&limit=200').then(function (res) {
            var msgs = (res && res.data && res.data.messages) || [];
            box.innerHTML = '';
            if (!msgs.length) { box.textContent = '（无消息）'; return; }
            if (filterNodeKey) {
                var filtered = msgs.filter(function (m) {
                    var meta = null;
                    try { meta = m.meta_json ? JSON.parse(m.meta_json) : null; } catch (e) { meta = null; }
                    return meta && String(meta.node_key || '') === String(filterNodeKey);
                });
                // 用户输入消息（本节点 prompt）meta 也带 node_key——过滤命中即采用，落空回退全量
                if (filtered.length) msgs = filtered;
            }
            msgs.forEach(function (m) {
                if (m.role === 'system') return; // 系统提示词不渲染（噪音大）
                var row = el('div', 'af-tx-row af-tx-' + (m.role || 'x'));
                var who = m.role === 'user' ? '👤 用户'
                    : m.role === 'tool' ? '🔧 ' + (m.tool_name || '工具')
                    : '🤖 ' + (m.agent_code || m.role || '智能体');
                var head = el('div', 'af-tx-who', who + (m.model_code ? ' · ' + m.model_code : ''));
                var body = el('div', 'af-tx-body');
                var content = String(m.content || '');
                // 工具消息裁剪参数噪音；助手消息完整保留（观察详情是全量语义）
                if (m.role === 'tool' && content.length > 600) content = content.slice(0, 600) + '…';
                body.textContent = content || (m.role === 'assistant' && m.tool_calls ? '[工具调用] ' + m.tool_calls : '（空）');
                row.appendChild(head);
                row.appendChild(body);
                box.appendChild(row);
            });
            box.scrollTop = 0;
        }).catch(function () { box.textContent = '加载失败'; });
    };

    /* 运行会话查找：node-sessions 装载时建的 run_id→session_id 映射（kind=run 共享会话）。 */
    FlowApp.prototype._findRunSession = function (runId, cb) {
        var sid = ((this.inspect.runSessionMap || {})[parseInt(runId, 10)]) || 0;
        cb(sid);
    };

    FlowApp.prototype.renderInspectList = function () {
        if (!this.$inspectList) return;
        var self = this;
        this.$inspectList.innerHTML = '';
        var tab = this.inspect.tab;

        if (tab === 'exec') {
            this._renderExecTab();
            return;
        }
        if (tab === 'errors') {
            this._renderErrorsTab();
            return;
        }
        // 产物 tab（沿用原逻辑）
        var data = this.inspect.deliverables || [];
        if (!data.length) {
            this.$inspectList.appendChild(el('div', 'af-inspect-empty', '该节点暂无产物'));
            return;
        }
        data.forEach(function (item) {
            var card = el('div', 'af-inspect-item');
            var titleEl = el('div', 'af-inspect-item-title');
            var metaEl = el('div', 'af-inspect-item-meta');
            var kind = (item.type || 'file').toLowerCase();
            var icon = kind.indexOf('video') >= 0 ? '🎬' : (kind.indexOf('image') >= 0 ? '🖼' : '📄');
            titleEl.textContent = icon + ' ' + (item.name || ('#' + item.deliverable_id));
            metaEl.textContent = fmtTimeAgo(item.created_time) + ' · ' + (item.type || 'file');
            card.addEventListener('click', function () {
                window.location.href = '/agent/frontend/team?view=deliverables&dlv=' + encodeURIComponent(item.deliverable_id);
            });
            card.appendChild(titleEl);
            card.appendChild(metaEl);
            self.$inspectList.appendChild(card);
        });
    };

    /* 执行 tab：按 run 倒序分组渲染
       组头「▶ run#12 · 完成 · 2m13s」；组内行「agent_code · model · 状态 · 时长 · ↻n」点击内联
       展开 transcript（本节点 meta 过滤）；组尾附节点任务会话（派单/助手类）。 */
    FlowApp.prototype._renderExecTab = function () {
        var self = this;
        var nodeRuns = this.inspect.nodeRuns || [];
        var sessions = this.inspect.sessions || [];
        if (!nodeRuns.length && !sessions.length) {
            this.$inspectList.appendChild(el('div', 'af-inspect-empty', '该节点暂无执行记录'));
            return;
        }
        var statusText = { pending: '排队', running: '执行中', done: '完成', failed: '失败', skipped: '跳过' };
        // 分组：run_id → {rows[], run_status, run_created_time}
        var groups = {};
        var order = [];
        nodeRuns.forEach(function (nr) {
            var rid = parseInt(nr.run_id, 10) || 0;
            if (!groups[rid]) {
                groups[rid] = { rows: [], run_status: nr.run_status || '', run_created_time: nr.run_created_time || 0 };
                order.push(rid);
            }
            groups[rid].rows.push(nr);
            // 同一 run 多行（重复执行）：run 状态以最新行的快照为准
            groups[rid].run_status = nr.run_status || groups[rid].run_status;
            groups[rid].run_created_time = Math.max(groups[rid].run_created_time, nr.run_created_time || 0);
        });
        order.sort(function (a, b) { return (groups[b].run_created_time || b) - (groups[a].run_created_time || a); });
        order.forEach(function (rid) {
            var g = groups[rid];
            var grp = el('div', 'af-exec-group');
            // 组头：run 粒度信息
            var headRow = el('div', 'af-exec-group-head');
            var icon = g.run_status === 'done' ? '✔' : g.run_status === 'failed' ? '✘' : g.run_status === 'running' ? '▶' : '●';
            var headText = 'run#' + rid + ' · ' + (statusText[g.run_status] || g.run_status || '未知');
            var f0 = g.rows[0];
            if (f0 && f0.finished_time && f0.started_time && f0.finished_time >= f0.started_time) {
                var dur = f0.finished_time - f0.started_time;
                headText += ' · ' + (dur >= 60 ? Math.floor(dur / 60) + 'm' + (dur % 60) + 's' : dur + 's');
            }
            headText += ' · ' + fmtTimeAgo(g.run_created_time);
            headRow.appendChild(el('span', 'af-exec-group-icon st-' + (g.run_status || 'x'), icon));
            headRow.appendChild(el('span', 'af-exec-group-title', headText));
            grp.appendChild(headRow);
            // 组内行：node_run 粒度
            g.rows.forEach(function (nr) {
                var row = el('div', 'af-exec-row st-' + (nr.status || 'x'));
                var parts = [];
                parts.push(nr.agent_code ? '🤖 ' + nr.agent_code : '🤖 角色默认');
                if (nr.model_code) parts.push(nr.model_code);
                parts.push(statusText[nr.status] || nr.status || '?');
                if (nr.duration_ms) parts.push((nr.duration_ms / 1000).toFixed(1) + 's');
                if ((parseInt(nr.retry_count, 10) || 0) > 0) parts.push('↻' + nr.retry_count);
                row.appendChild(el('span', 'af-exec-row-text', parts.join(' · ')));
                row.title = '点击展开该次执行的完整对话（节点工作明细）';
                row.addEventListener('click', function (e) {
                    e.stopPropagation();
                    var existing = row.querySelector('.af-inspect-transcript');
                    if (existing) { existing.remove(); return; }
                    var box = el('div', 'af-inspect-transcript', '查找会话…');
                    row.appendChild(box);
                    self._findRunSession(rid, function (sid) {
                        if (!sid) {
                            box.textContent = nr.error ? ('错误：' + nr.error) : '（该次执行无会话记录）';
                            if (nr.error) box.classList.add('is-error');
                            return;
                        }
                        self._expandTranscript(box, sid, self.inspect.nodeKey);
                    });
                });
                grp.appendChild(row);
            });
            self.$inspectList.appendChild(grp);
        });
        // 组尾：节点任务会话（派单/助手类）
        if (sessions.length) {
            var secHead = el('div', 'af-exec-group-head af-exec-sessions-head');
            secHead.appendChild(el('span', 'af-exec-group-title', '节点任务会话（派单/助手）'));
            this.$inspectList.appendChild(secHead);
            sessions.forEach(function (item) {
                var row = el('div', 'af-exec-row');
                row.appendChild(el('span', 'af-exec-row-text',
                    '✎ ' + (item.title || ('会话 #' + item.session_id))));
                var meta = el('div', 'af-inspect-item-meta',
                    fmtTimeAgo(item.updated_at) + ' · ' + (item.message_count || 0) + ' 条消息');
                row.appendChild(meta);
                row.title = '点击展开会话明细';
                row.addEventListener('click', function (e) {
                    e.stopPropagation();
                    var existing = row.querySelector('.af-inspect-transcript');
                    if (existing) { existing.remove(); return; }
                    var box = el('div', 'af-inspect-transcript', '加载对话…');
                    row.appendChild(box);
                    self._expandTranscript(box, item.session_id, '');
                });
                self.$inspectList.appendChild(row);
            });
        }
    };

    /* 异常 tab：统一时间线条目；点击行内展开错误全文 + 重试链 */
    FlowApp.prototype._renderErrorsTab = function () {
        var self = this;
        var items = this.inspect.errors || [];
        if (!items.length) {
            this.$inspectList.appendChild(el('div', 'af-inspect-empty', '该节点暂无异常记录'));
            return;
        }
        var kindMeta = {
            node_failed: { icon: '✘', label: '节点失败' },
            node_retry: { icon: '↻', label: '节点重试' },
            llm_retry: { icon: '⚡', label: 'LLM 重试' },
            llm_failover: { icon: '⇄', label: '模型切换' },
            filelock: { icon: '🔒', label: '文件锁' },
        };
        items.forEach(function (item) {
            var km = kindMeta[item.kind] || { icon: '⚠', label: item.kind };
            var row = el('div', 'af-exec-row af-err-row k-' + item.kind);
            var titleText = item.title || km.label;
            row.appendChild(el('span', 'af-exec-row-text', km.icon + ' ' + titleText));
            row.appendChild(el('div', 'af-inspect-item-meta', km.label + ' · ' + fmtTimeAgo(item.time)));
            row.title = '点击展开错误全文与重试链';
            row.addEventListener('click', function (e) {
                e.stopPropagation();
                var existing = row.querySelector('.af-err-detail');
                if (existing) { existing.remove(); return; }
                var box = el('div', 'af-err-detail');
                // detail 可能是 pretty JSON——解析后提取关键字段 + 原文附录
                var detailRaw = String(item.detail || '');
                var obj = null;
                try { obj = JSON.parse(detailRaw); } catch (errParse) { obj = null; }
                if (obj && typeof obj === 'object') {
                    var lines = [];
                    if (obj.attempt) lines.push('第 ' + obj.attempt + (obj.max_attempts ? '/' + obj.max_attempts : '') + ' 次尝试');
                    if (obj.category) lines.push('类别：' + obj.category);
                    if (obj.sleep) lines.push('退避等待：' + obj.sleep + 's');
                    if (obj.from || obj.to) lines.push('模型切换：' + (obj.from || '?') + ' → ' + (obj.to || '?'));
                    if (obj.outcome) lines.push('结果：' + (obj.outcome === 'success' ? '切换后成功' : '切换后仍失败'));
                    if (obj.error) lines.push('错误：' + obj.error);
                    if (obj.path) lines.push('文件：' + obj.path);
                    if (obj.waited_seconds) lines.push('等待时长：约 ' + Math.round(obj.waited_seconds / 60) + ' 分钟');
                    if (lines.length) {
                        box.appendChild(el('div', 'af-err-detail-lines', lines.join('\n')));
                    } else {
                        box.appendChild(el('div', 'af-err-detail-lines', detailRaw));
                    }
                } else if (detailRaw) {
                    box.appendChild(el('div', 'af-err-detail-lines', detailRaw));
                } else {
                    box.appendChild(el('div', 'af-err-detail-lines', '（无详情）'));
                }
                // 重试链：同 run/node_run 的其他条目（时间正序串成链）
                var ref = item.ref || {};
                var chain = items.filter(function (it) {
                    var r = it.ref || {};
                    return it !== item && ref.run_id && r.run_id === ref.run_id
                        && ['node_retry', 'llm_retry', 'llm_failover'].indexOf(it.kind) >= 0;
                }).sort(function (a, b) { return a.time - b.time; });
                if (chain.length) {
                    var chainEl = el('div', 'af-err-chain');
                    chainEl.appendChild(el('div', 'af-err-chain-title', '重试链（同次运行）'));
                    chain.forEach(function (c) {
                        var ck = (kindMeta[c.kind] || {}).label || c.kind;
                        chainEl.appendChild(el('div', 'af-err-chain-row', fmtTimeAgo(c.time) + ' · ' + ck + ' · ' + (c.title || '')));
                    });
                    box.appendChild(chainEl);
                }
                row.appendChild(box);
            });
            self.$inspectList.appendChild(row);
        });
    };

    /** 画布会话模型选择器：首项「自动」=服务端推荐模型，其余为全部文本模型 */
    /** 聊天区跟随滚动（2026-12-24）：贴底才自动跟随，用户上翻阅读不抢滚动；
     *  下一帧再滚，保证刚追加的内容已完成布局，能真正到底。 */
    FlowApp.prototype.stickChatScroll = function () {
        var box = this.$chatMsgs;
        if (!box) return;
        if (box.__afFollowBound !== true) {
            box.__afFollowBound = true;
            box.__afFollow = true;
            box.addEventListener('scroll', function () {
                box.__afFollow = (box.scrollHeight - box.scrollTop - box.clientHeight) < 48;
            });
        }
        if (box.__afFollow === false) return;
        window.requestAnimationFrame(function () { box.scrollTop = box.scrollHeight; });
    };

    /** 思考过程块：标题可点，收起 / 展开正文（2026-12-24 用户要求）。 */
    FlowApp.prototype.thinkBlock = function () {
        var wrap = el('div', 'af-chat-thinking');
        var head = el('div', 'af-think-label af-think-toggle');
        var caret = el('span', 'af-think-caret', '▾');
        head.appendChild(caret);
        head.appendChild(document.createTextNode('思考过程'));
        head.title = '收起 / 展开思考过程';
        var body = el('div', 'af-think-body', '');
        head.addEventListener('click', function () {
            var on = wrap.classList.toggle('af-think-collapsed');
            caret.textContent = on ? '▸' : '▾';
        });
        wrap.appendChild(head);
        wrap.appendChild(body);
        return { wrap: wrap, head: head, body: body, caret: caret };
    };

    /** 默认「自动」模型 = auto-free 路由（2026-12-24 用户裁决）：
     *  目录里有 auto/free 就优先，其次任一 free 模型，最后才用服务端推荐。 */
    FlowApp.prototype.defaultAutoModelCode = function (serverCode) {
        var models = this.models || [];
        var i;
        for (i = 0; i < models.length; i++) {
            if (models[i] && models[i].code === 'auto/free') return 'auto/free';
        }
        for (i = 0; i < models.length; i++) {
            var m = models[i];
            if (m && m.code && /free/i.test(String(m.code) + ' ' + String(m.name || ''))) return m.code;
        }
        return serverCode || '';
    };

    FlowApp.prototype.fillChatModelSelect = function () {
        var sel = this.$chatModel;
        if (!sel) return;
        var self = this;
        var autoCode = this.defaultAutoModelCode(this.chat.autoModelCode || this.chat.modelCode);
        sel.innerHTML = '';
        var auto = document.createElement('option');
        auto.value = '__auto__';
        auto.textContent = '自动 · ' + (autoCode || '服务端推荐');
        sel.appendChild(auto);
        var seen = {};
        (this.models || []).forEach(function (m) {
            if (!m || !m.code || seen[m.code]) return;
            seen[m.code] = true;
            var opt = document.createElement('option');
            opt.value = m.code;
            opt.textContent = (m.name || m.code) + (m.supplier ? ' · ' + m.supplier : '');
            sel.appendChild(opt);
        });
        // 当前生效值不在目录里（如服务端推荐未列入）也补一项，避免显示空白
        var cur = this.chat.modelCode || '';
        if (cur !== '' && cur !== autoCode && !seen[cur]) {
            var opt2 = document.createElement('option');
            opt2.value = cur;
            opt2.textContent = cur;
            sel.appendChild(opt2);
            seen[cur] = true;
        }
        sel.value = (cur !== '' && cur !== autoCode) ? cur : '__auto__';
        sel.onchange = function () {
            self.chat.modelCode = sel.value === '__auto__' ? autoCode : sel.value;
        };
        // 模型树形选择器：__auto__ 为置顶伪选项，选中经 select.onchange 映射回 autoCode
        if (window.WelineModelPicker) {
            var autoLabel = '自动 · ' + (autoCode || '服务端推荐');
            if (!self.chatModelPicker) {
                self.chatModelPicker = WelineModelPicker.attach(sel, {
                    models: self.models || [],
                    placeholder: '自动',
                    extraOptions: [{ value: '__auto__', label: autoLabel }],
                });
            } else {
                self.chatModelPicker.extraOptions = [{ value: '__auto__', label: autoLabel }];
                self.chatModelPicker.refresh(self.models || []);
            }
            if (self.chatModelPicker && self.chatModelPicker._syncFromSelect) {
                self.chatModelPicker._syncFromSelect();
            }
        }
    };

    FlowApp.prototype.openChatWorkbench = function () {
        if (!this.chat.sessionId) return;
        window.location.href = '/agent/frontend/chat?session=' + this.chat.sessionId;
    };

    FlowApp.prototype.addChatMsg = function (role, text, meta) {
        if (!this.$chatMsgs) return null;
        var msg = el('div', 'af-chat-msg ' + role);
        msg.textContent = text || '';
        if (meta) {
            var m = el('div', 'af-chat-meta', meta);
            msg.appendChild(m);
        }
        this.$chatMsgs.appendChild(msg);
        this.$chatMsgs.scrollTop = this.$chatMsgs.scrollHeight;
        return msg;
    };

    FlowApp.prototype.loadChatHistory = function () {
        var self = this;
        if (!this.chat.sessionId || !this.$chatMsgs) return;
        apiGet(CHAT_API + '/history?session_id=' + this.chat.sessionId + '&limit=50').then(function (res) {
            if (!res || !res.success || !res.data) return;
            var msgs = res.data.messages || [];
            if (!msgs.length) {
                // BUG-22（2026-11-28 实测立法）：画布会话空态原先只有一句
                // 「会话已就绪」——面板大片空白，新用户完全不知道这个框能
                // 干什么。按 mode 给引导+可点击示例（点击直接填入输入框）。
                self.seedChatEmptyGuide();
                return;
            }
            self.$chatMsgs.innerHTML = '';
            // BUG-313：重进历史恢复镜像 live 渲染纪律——tool 消息折叠为
            // 过程行（原先无 role 过滤全映射 assistant，原始 JSON 大包气泡
            // 灌满面板：sess2724 实测 594/582 字符 JSON 直接怼脸）；
            // system 跳过；空内容 assistant（纯工具调用中间态）跳过。
            msgs.forEach(function (m) {
                var role = String(m.role || '');
                if (role === 'system') return;
                if (role === 'user') {
                    self.addChatMsg('user', m.content || '', '');
                    return;
                }
                if (role === 'tool') {
                    var skill = String(m.skill_code || m.tool_name || 'tool');
                    var text = String(m.content || '');
                    var brief = text.length > 90 ? text.slice(0, 90) + '…' : text;
                    var proc = el('div', 'af-chat-proc');
                    proc.appendChild(el('div', 'af-proc-line tool', '⚙ ' + skill + ' → ' + brief));
                    self.$chatMsgs.appendChild(proc);
                    return;
                }
                if (!m.content) return;
                self.addChatMsg('assistant', m.content, m.model_code ? String(m.model_code) : '');
            });
            self.$chatMsgs.scrollTop = self.$chatMsgs.scrollHeight;
        });
    };

    /**
     * 刷新/深链落地时恢复画布会话：
     * canvas-session 按 (mode, flow_id, node_key) 确定性复用活跃会话，
     * 这里只取回 session_id 并加载历史消息，不新建会话、不抢占输入焦点。
     */
    FlowApp.prototype.restoreCanvasChat = function (flowId) {
        var self = this;
        if (!flowId || this.chat.sessionId > 0) return;
        apiPost(API + '/canvas-session', { flow_id: flowId, mode: 'build' }).then(function (res) {
            if (!res || !res.success || !res.data) return;
            var d = res.data;
            self.chat.sessionId = d.session_id;
            self.chat.mode = 'build';
            self.chat.flowId = d.flow_id;
            self.chat.nodeKey = '';
            self.chat.nodeLabel = '';
            self.chat.autoModelCode = d.model_code || '';
            if (!self.chat.modelCode) self.chat.modelCode = d.model_code || '';
            self.loadChatHistory();
        }).catch(function () {});
    };

    /**
     * BUG-22：画布会话空态引导——按 mode 给一句人话说明+2~3 条可点击示例。
     * 示例点击填入输入框（不自动发送，用户可改）；有消息后不渲染。
     */
    FlowApp.prototype.seedChatEmptyGuide = function () {
        if (!this.$chatMsgs) return;
        var self = this;
        // 先清旧引导：切 mode 后残留的示例属于上一 mode，必须重绘
        this.$chatMsgs.querySelectorAll('.af-chat-example, .af-chat-guide-hint').forEach(function (x) { x.remove(); });
        // 已有真实消息时不播种（示例只服务空态）
        if (this.$chatMsgs.querySelector('.af-chat-msg.user, .af-chat-msg.assistant')) return;
        var mode = this.chat.mode || 'build';
        var guides = {
            build: {
                hint: '用一句话描述你想要的流程，助手帮你画出节点编排。试试：',
                examples: [
                    '每天上午生成一篇产品博客并发布',
                    '做一个需求拆解→开发→评审→测试的研发流水线',
                    '给现有流程增加一个交付前审核节点'
                ]
            },
            assist: {
                hint: '节点助手帮你优化当前选中节点的提示词与配置。试试：',
                examples: ['优化这个节点的提示词', '这个角色需要哪些技能', '为什么这个节点上次执行失败']
            },
            task: {
                hint: '直接向选中的节点角色下达一次性任务。试试：',
                examples: ['调研三个竞品的定价策略', '把上次产物整理成发布稿']
            },
            live: { hint: '', examples: [] }
        };
        var g = guides[mode] || guides.build;
        if (!g.hint) return;
        var hintMsg = this.addChatMsg('system', g.hint);
        if (hintMsg) hintMsg.classList.add('af-chat-guide-hint');
        g.examples.forEach(function (text) {
            var chip = el('button', 'af-chat-example', text);
            chip.type = 'button';
            chip.addEventListener('click', function () {
                if (self.$chatInput) {
                    self.$chatInput.value = text;
                    self.$chatInput.focus();
                }
            });
            self.$chatMsgs.appendChild(chip);
        });
        this.$chatMsgs.scrollTop = this.$chatMsgs.scrollHeight;
    };

    /**
     * 端侧语音输入：Web Speech API（SpeechRecognition/webkitSpeechRecognition）。
     * 浏览器不支持时隐藏麦克风按钮；识别文本只填入输入框不自动发送，
     * 用户可校对后回车/点发送——对 build/assist/task/dispatch/optimize 全模式通用。
     */
    FlowApp.prototype.initVoiceInput = function () {
        var btn = this.$chatMic;
        if (!btn) return;
        var SR = window.SpeechRecognition || window.webkitSpeechRecognition;
        // 无 Web Speech API 不再隐藏按钮：走服务端录音转写兜底
        var self = this;
        this._sr = null;
        this._sttServerSide = !SR;
        btn.addEventListener('click', function () {
            // 服务端录音转写进行中 → 再点停止
            if (self._mediaRec || self._mediaRecStarting) {
                if (self._mediaRec) { try { self._mediaRec.stop(); } catch (e) {} }
                return;
            }
            if (self._sr) {
                try { self._sr.stop(); } catch (e) {}
                return;
            }
            // 已知 SR 不可用 → 直接服务端转写
            if (!SR || self._sttServerSide) { self._startServerStt(); return; }
            var launch = function () {
            var rec;
            try { rec = new SR(); } catch (e) { btn.style.display = 'none'; return; }
            rec.lang = (navigator.language || 'zh-CN');
            rec.interimResults = true;
            rec.continuous = false;
            var base = (self.$chatInput.value || '').trim();
            if (base !== '') base += ' ';
            rec.onresult = function (ev) {
                var text = '';
                for (var i = 0; i < ev.results.length; i++) {
                    text += ev.results[i][0].transcript;
                }
                self.$chatInput.value = base + text;
            };
            rec.onend = function () {
                self._sr = null;
                btn.classList.remove('recording');
                btn.title = '语音输入';
            };
            rec.onerror = function (ev) {
                var err = ev && ev.error;
                var msg = null;
                if (err === 'not-allowed') {
                    msg = '麦克风权限被拒绝：点击浏览器地址栏左侧的权限图标，允许麦克风后重试';
                } else if (err === 'network' || err === 'service-not-allowed') {
                    // 浏览器语音识别服务不可达/被禁 → 自动切服务端录音转写
                    self._sttServerSide = true;
                    self.addChatMsg('system', '浏览器语音识别不可用（' + (err === 'network' ? '识别服务不可达' : '识别服务被禁用') + '），已切换录音转写模式');
                    try { rec.stop(); } catch (e) {}
                    setTimeout(function () { self._startServerStt(); }, 300);
                    return;
                } else if (err === 'audio-capture') {
                    msg = '未检测到麦克风设备，请检查系统音频输入设置';
                } else if (err === 'no-speech') {
                    msg = '没有听到语音内容，请靠近麦克风重试';
                } else if (err && err !== 'aborted') {
                    msg = '语音识别失败：' + err;
                }
                if (msg) self.addChatMsg('system', msg);
                try { rec.stop(); } catch (e) {}
            };
            self._sr = rec;
            btn.classList.add('recording');
            btn.title = '点击停止';
            try {
                rec.start();
            } catch (e) {
                self._sr = null;
                btn.classList.remove('recording');
            }
            };
            // 权限预检：已拒绝直接提示不再空转；待授权先告知用户去弹窗点「允许」
            if (navigator.permissions && navigator.permissions.query) {
                navigator.permissions.query({ name: 'microphone' }).then(function (st) {
                    if (st.state === 'denied') {
                        self.addChatMsg('system', '麦克风权限被拒绝：点击浏览器地址栏左侧的权限图标，允许麦克风后重试');
                        return;
                    }
                    if (st.state === 'prompt') {
                        self.addChatMsg('system', '即将请求麦克风权限：请在浏览器弹出的授权框中点击「允许」');
                    }
                    launch();
                }).catch(launch);
            } else {
                launch();
            }
        });
    };

    /* 服务端录音转写：MediaRecorder 录音 → POST /chat/transcribe → 文本回填输入框。
       触发场景：无 Web Speech API、SR 报 network/service-not-allowed、或已切换模式。 */
    FlowApp.prototype._startServerStt = function () {
        var self = this, btn = this.$chatMic, input = this.$chatInput;
        if (!btn || !input) return;
        if (this._mediaRec || this._mediaRecStarting) return;
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || !window.MediaRecorder) {
            this.addChatMsg('system', '当前浏览器不支持录音转写，请使用最新版 Chrome/Edge/Safari');
            return;
        }
        this._mediaRecStarting = true;
        navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
            self._mediaRecStarting = false;
            if (self._mediaRec || self._sr) { stream.getTracks().forEach(function (t) { t.stop(); }); return; }
            var mime = '';
            ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4', 'audio/ogg;codecs=opus'].forEach(function (m) {
                if (!mime && MediaRecorder.isTypeSupported(m)) mime = m;
            });
            var rec;
            try {
                rec = mime ? new MediaRecorder(stream, { mimeType: mime }) : new MediaRecorder(stream);
            } catch (e) {
                stream.getTracks().forEach(function (t) { t.stop(); });
                self.addChatMsg('system', '录音初始化失败：' + e.message);
                return;
            }
            self._mediaStream = stream;
            self._mediaRec = rec;
            var chunks = [];
            rec.ondataavailable = function (e) { if (e.data && e.data.size > 0) chunks.push(e.data); };
            rec.onstop = function () {
                stream.getTracks().forEach(function (t) { t.stop(); });
                self._mediaRec = null;
                self._mediaStream = null;
                btn.classList.remove('recording');
                btn.title = '语音输入';
                var type = rec.mimeType || mime || 'audio/webm';
                var blob = new Blob(chunks, { type: type });
                if (!blob.size) {
                    self.addChatMsg('system', '未录到音频内容，请重试');
                    return;
                }
                self._transcribeBlob(blob, input);
            };
            try {
                rec.start();
            } catch (e) {
                self._mediaRec = null;
                stream.getTracks().forEach(function (t) { t.stop(); });
                self.addChatMsg('system', '录音启动失败：' + e.message);
                return;
            }
            btn.classList.add('recording');
            btn.title = '录音中，点击停止并转写';
        }).catch(function (err) {
            self._mediaRecStarting = false;
            var denied = err && (err.name === 'NotAllowedError' || err.name === 'SecurityError');
            self.addChatMsg('system', denied
                ? '麦克风权限被拒绝：点击浏览器地址栏左侧的权限图标，允许麦克风后重试'
                : '无法访问麦克风：' + ((err && err.message) || '设备不可用'));
        });
    };

    /* blob → base64 → POST 转写 → 回填输入框（不自动发送，用户校对后发） */
    FlowApp.prototype._transcribeBlob = function (blob, input) {
        var self = this, btn = this.$chatMic;
        btn.classList.add('recording');
        btn.title = '转写中…';
        var reader = new FileReader();
        reader.onload = function () {
            var dataUrl = String(reader.result || '');
            var comma = dataUrl.indexOf(',');
            var b64 = comma >= 0 ? dataUrl.slice(comma + 1) : dataUrl;
            var type = (blob.type || '').toLowerCase();
            var fmt = type.indexOf('mp4') >= 0 || type.indexOf('m4a') >= 0 ? 'mp4'
                : (type.indexOf('ogg') >= 0 ? 'ogg' : 'webm');
            fetch('/agent/api/v1/chat/transcribe', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ audio_base64: b64, format: fmt }),
                credentials: 'same-origin',
            }).then(function (r) { return r.json(); }).then(function (res) {
                btn.classList.remove('recording');
                btn.title = '语音输入';
                if (res && res.success && res.data && res.data.text) {
                    var txt = String(res.data.text).trim();
                    if (txt) {
                        var cur = (input.value || '').trim();
                        input.value = cur ? cur + ' ' + txt : txt;
                        input.dispatchEvent(new Event('input'));
                        input.focus();
                    } else {
                        self.addChatMsg('system', '未识别到语音内容，请重试');
                    }
                } else {
                    self.addChatMsg('system', '语音转写失败：' + ((res && res.msg) || '未知错误'));
                }
            }).catch(function () {
                btn.classList.remove('recording');
                btn.title = '语音输入';
                self.addChatMsg('system', '语音转写请求失败，请检查网络后重试');
            });
        };
        reader.onerror = function () {
            btn.classList.remove('recording');
            btn.title = '语音输入';
            self.addChatMsg('system', '音频读取失败，请重试');
        };
        reader.readAsDataURL(blob);
    };

    FlowApp.prototype.sendChat = function () {
        var self = this;
        var text = (this.$chatInput.value || '').trim();
        if (this.chat.busy) return;
        // 节点动作模式（派单/优化提示词）：一次性动作，不走会话回合；optimize 允许空文本=全面优化
        if (this.chat.mode === 'dispatch' || this.chat.mode === 'optimize') {
            if (this.chat.mode === 'dispatch' && !text) return;
            this.$chatInput.value = '';
            this.addChatMsg('user', text !== '' ? text : '（全面优化）');
            if (this.chat.mode === 'dispatch') this.sendNodeDispatch(text);
            else this.sendNodeOptimize(text);
            return;
        }
        if (!text) return;
        if (!this.chat.sessionId) {
            // BUG-352 修复：首访面板 sessionId 恒 0——canvas-session 只有点了 build tab 或
            // 「AI 生成」按钮才会创建，而空态引导chip/输入框 boot 即可见可打字。
            // 用户直接打字发送走死路（notify toast 一闪即没人均自评哑弹）。
            // 修复：build/assist/task 模式懒建会话后重放发送——发送即开会是用户心智默认。
            // live 模式由 openNodeLive 负责建会话，不可能走到这；守卫留底。
            if (this.chat.mode === 'live') {
                notify('会话未就绪，请重新打开');
                return;
            }
            if (this._sessionCreating) return; // 双击/回车连击防并发建会话
            this._sessionCreating = true;
            var self2 = this;
            var createMode = this.chat.mode || 'build';
            apiPost(API + '/canvas-session', {
                flow_id: this.chat.flowId || this.flowId || 0,
                mode: createMode,
                node_key: this.chat.nodeKey || '',
                name: (this.$name && this.$name.value || '').trim(),
                description: (this.$desc && this.$desc.value || '').trim(),
            }).then(function (res) {
                self2._sessionCreating = false;
                if (!res || !res.success || !res.data || !res.data.session_id) {
                    notify((res && res.msg) || '会话创建失败，请重试');
                    return;
                }
                var d = res.data;
                if (d.flow_id && d.flow_id !== self2.flowId) {
                    self2.openFlow(d.flow_id);
                }
                self2.chat.sessionId = d.session_id;
                self2.chat.flowId = d.flow_id;
                self2.chat.autoModelCode = d.model_code || '';
                if (!self2.chat.modelCode) self2.chat.modelCode = d.model_code || '';
                // 输入原文未清——sendChat 重读即原文，无丢失
                self2.sendChat();
            }).catch(function () {
                self2._sessionCreating = false;
                notify('会话创建失败（网络错误或超时），请重试');
            });
            return;
        }
        this.chat.busy = true;
        if (this.$chatSend) this.$chatSend.disabled = true;
        this.$chatInput.value = '';
        this.addChatMsg('user', text);
        // live 模式：记录乐观渲染内容——history 增量里同一行不重复渲染
        if (this.chat.mode === 'live' && this.chat.live) {
            this.chat.live.pendingUserEcho = text;
            this.chat.live.pendingUserEchoAt = Date.now();
        }

        var apiPromise;
        try {
            apiPromise = (window.WelineApiModule && window.WelineApiModule.resource)
                ? Promise.resolve(window.WelineApiModule)
                : (window.Weline && typeof window.Weline.load === 'function'
                    ? window.Weline.load('api') : Promise.reject(new Error('API client unavailable')));
        } catch (e) {
            this.chat.busy = false;
            if (this.$chatSend) this.$chatSend.disabled = false;
            this.addChatMsg('system', 'API client unavailable');
            return;
        }

        var assistantEl = null;
        var assistantText = '';
        var toolNotes = [];
        // 回合失败标记：失败终态不补「（无输出）」兜底气泡（失败行本身已说明）
        var turnFailed = false;

        // 过程区：agent_info / tool / thinking / dispatch 等实时过程行，
        // 渲染在最终回答气泡之前，用户能看到「思考等过程」
        var procEl = null;
        var pendingLine = null;
        var thinkEl = null;
        var thinkBody = null;
        var thinkText = '';
        var ensureProc = function () {
            if (!procEl) {
                procEl = el('div', 'af-chat-proc');
                self.$chatMsgs.appendChild(procEl);
                self.stickChatScroll();
            }
            if (pendingLine && pendingLine.parentNode) {
                pendingLine.parentNode.removeChild(pendingLine);
                pendingLine = null;
            }
            return procEl;
        };
        var addProcLine = function (cls, text) {
            var line = el('div', 'af-proc-line ' + (cls || 'info'), text);
            ensureProc().appendChild(line);
            self.stickChatScroll();
        };
        var ensureThink = function () {
            if (!thinkEl) {
                var tb = self.thinkBlock();
                thinkEl = tb.wrap;
                thinkBody = tb.body;
                ensureProc().appendChild(thinkEl);
            }
            return thinkEl;
        };
        // 发送即给「思考中…」占位，避免长思考期界面静默
        procEl = el('div', 'af-chat-proc');
        pendingLine = el('div', 'af-proc-line pending', '思考中…');
        procEl.appendChild(pendingLine);
        self.$chatMsgs.appendChild(procEl);
        self.stickChatScroll();

        apiPromise.then(function (api) {
            var turnInput = {
                message: text,
                session_id: self.chat.sessionId,
                flow_scope: {
                    flow_id: self.chat.flowId || self.flowId,
                    node_key: self.chat.nodeKey || '',
                },
                channel: 'web',
                request_id: 'flowchat_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 10),
            };
            if (self.chat.modelCode) turnInput.model_code = self.chat.modelCode;
            if (self.chat.agentCode) turnInput.agent_code = self.chat.agentCode;
            return api.resource('runtime_task').start({
                type_code: 'agent.chat_turn',
                input: turnInput,
            }, { silent: true });
        }).then(function (task) {
            var handle = task && typeof task === 'object' ? task : null;
            if (!handle || typeof handle.task_id !== 'string' || typeof handle.lease_id !== 'string'
                || typeof handle.stream_channel !== 'string') {
                self.addChatMsg('system', '任务启动响应无效');
                self.chat.busy = false;
                if (self.$chatSend) self.$chatSend.disabled = false;
                return;
            }
            // live 模式：登记本面板自发回合——轮询重发现时不得当作旁观回合重放（否则双份渲染）
            if (self.chat.live) self.chat.live.mineTaskId = handle.task_id;
            return apiPromise.then(function (api) {
                var stream = api.createStream(handle.stream_channel, {
                    task_id: handle.task_id,
                    lease_id: handle.lease_id,
                }, {
                    eventTypes: [
                        'attempt_reset', 'chunk', 'thinking', 'agent_info',
                        'tool_call', 'tool_result', 'tool_request',
                        'iteration', 'agent_status', 'content_replace',
                        'llm_retry', 'llm_failover',
                        'team_dispatch', 'mention_reply',
                        'approval_request', 'approval_result', 'goal_round',
                        'done', 'completed', 'failed', 'cancelled',
                        'expired', 'recovery_unsafe', 'event_backlog_limit', 'terminal',
                    ],
                    storageKey: 'agent-flowchat:' + handle.task_id,
                });
                var finish = function () {
                    self.chat.busy = false;
                    if (self.$chatSend) self.$chatSend.disabled = false;
                    if (assistantEl) assistantEl.classList.remove('streaming');
                    // live 模式：登记 SSE 渲染出的正文（气泡元素已在 chunk 时登记，此处仅清 streaming 类）
                    if (self.chat.live) {
                        self.chat.live.sseAnswerText = assistantText || '';
                    }
                    if (pendingLine && pendingLine.parentNode) {
                        pendingLine.parentNode.removeChild(pendingLine);
                        pendingLine = null;
                    }
                    self.checkFlowVersion(false);
                };
                stream.addEventListener('attempt_reset', function () {
                    assistantEl = null;
                    assistantText = '';
                    toolNotes = [];
                    if (procEl && procEl.parentNode) procEl.parentNode.removeChild(procEl);
                    procEl = null; pendingLine = null; thinkEl = null; thinkBody = null; thinkText = '';
                });
                stream.addEventListener('agent_info', function (event) {
                    var p = streamPayload(event);
                    var who = [p.role_name, p.agent_code].filter(Boolean).join(' · ');
                    var model = p.model_code ? ' · ' + p.model_code : '';
                    addProcLine('info', '◆ ' + (who || 'agent') + model);
                });
                stream.addEventListener('thinking', function (event) {
                    var p = streamPayload(event);
                    var piece = p.content || p.chunk || '';
                    if (!piece) return;
                    ensureThink();
                    thinkText += piece;
                    thinkBody.textContent = thinkText;
                    self.$chatMsgs.scrollTop = self.$chatMsgs.scrollHeight;
                });
                stream.addEventListener('tool_call', function (event) {
                    var p = streamPayload(event);
                    var brief = toolBrief(p, false);
                    toolNotes.push('⚙ ' + brief);
                    addProcLine('tool', '⚙ ' + brief);
                });
                stream.addEventListener('tool_request', function (event) {
                    var p = streamPayload(event);
                    var calls = Array.isArray(p.tool_calls) ? p.tool_calls : [];
                    var names = calls.map(function (c) {
                        return c && (c.name || (c.function && c.function.name) || c.skill_code) || '';
                    }).filter(Boolean);
                    if (names.length) addProcLine('tool', '⚙ 请求工具：' + names.join(', '));
                });
                stream.addEventListener('iteration', function (event) {
                    var p = streamPayload(event);
                    addProcLine('info', '🔁 迭代 ' + (p.iteration || '?') + '/' + (p.max || '?'));
                });
                stream.addEventListener('agent_status', function (event) {
                    var p = streamPayload(event);
                    var msg = p.message || p.status || '';
                    if (msg) addProcLine('info', '· ' + msg);
                });
                // BUG-27 画布侧补盲（2026-12-03 R191）：渠道退避/换模型期间过程行必须
                // 说人话——chat 页早已消费 llm_retry/llm_failover，画布会话订阅清单却
                // 漏注册，failover 链烧 1-3 分钟用户只见「正在写答案…」冻结（虚假平静）。
                stream.addEventListener('llm_retry', function (event) {
                    var p = streamPayload(event);
                    var catMap = { overloaded: '渠道繁忙', timeout: '响应超时', network: '网络波动', quota: '额度受限', rate_limit: '限流' };
                    var cat = catMap[p.category] || '渠道异常';
                    var sleepTxt = p.sleep ? ('，' + p.sleep + 's 后重试') : '';
                    addProcLine('info', '⚠ ' + cat + sleepTxt + '（第 ' + (p.attempt || '?') + ' 次）…');
                });
                stream.addEventListener('llm_failover', function (event) {
                    // BUG-353 修复：failover 术语裸泄——内部模型码（grok-4.7/ernie-5.5-flash-preview
                    // 等供应商路由标识）对用户是噪音，用户只需感知「正在换路/已换路」。
                    // 保留短模型名族（glm/claude/gemini 等可辨识家族词）而去掉版本碎片后缀。
                    var p = streamPayload(event);
                    var familyName = function (code) {
                        var leaf = String(code || '').split('/').pop();
                        var m = /^(glm|claude|gemini|gpt|qwen|deepseek|kimi|grok|ernie|minimax|llama|mistral)/i.exec(leaf);
                        var fam = m ? m[1].toLowerCase() : '';
                        var famMap = { glm: 'GLM', claude: 'Claude', gemini: 'Gemini', gpt: 'GPT', qwen: 'Qwen', deepseek: 'DeepSeek', kimi: 'Kimi', grok: 'Grok', ernie: '文心', minimax: 'MiniMax', llama: 'Llama', mistral: 'Mistral' };
                        return famMap[fam] || '';
                    };
                    var toFam = familyName(p.to);
                    var toTxt = toFam ? (' ' + toFam) : '';
                    if (p.outcome === 'success') {
                        addProcLine('info', '⚡ 已切换备用通道' + toTxt + '，继续生成…');
                    } else {
                        addProcLine('info', '⚠ 当前通道异常，正在切换备用通道' + toTxt + '…');
                    }
                });
                stream.addEventListener('tool_result', function (event) {
                    var p = streamPayload(event);
                    var ok = p.success !== false;
                    var brief = toolBrief(p, true);
                    if (!ok) toolNotes.push('✗ ' + brief);
                    addProcLine(ok ? 'ok' : 'err', (ok ? '✓ ' : '✗ ') + brief);
                    // 画布补丁落库即版本+1：工具结果到达时立即探测刷新，实现准实时画布更新
                    var sk = String(p.skill_code || p.tool_name || '');
                    if (sk === 'flow.canvas' || sk.indexOf('canvas') >= 0) {
                        self.checkFlowVersion(false);
                    }
                });
                stream.addEventListener('team_dispatch', function (event) {
                    var p = streamPayload(event);
                    addProcLine('info', '⇢ ' + (p.line || 'team dispatch'));
                });
                stream.addEventListener('mention_reply', function (event) {
                    var p = streamPayload(event);
                    var who = [p.role_name, p.agent_code].filter(Boolean).join(' · ');
                    self.addChatMsg('assistant', p.text || '', who || 'agent');
                });
                stream.addEventListener('goal_round', function (event) {
                    var p = streamPayload(event);
                    addProcLine('info', '🎯 目标轮次 ' + (p.round || '?') + '/' + (p.max || '?'));
                });
                stream.addEventListener('approval_request', function (event) {
                    var p = streamPayload(event);
                    addProcLine('info', '⏸ 等待审批：' + (p.skill_code || p.tool_name || 'tool'));
                    // 交互审批卡（2026-12-01 立法）：抽屉会话此前对审批只渲染一行文字——
                    // 没有任何批准按钮，任何审批必死等 120s 超时。卡片复用
                    // /agent/api/v1/chat/tool-approval 端点，req_id 判重防多帧重复建卡；
                    // kind=permission 分支展示授权范围（missing_grants 建议授权串）。
                    var reqId = String(p.req_id || '');
                    if (reqId === '' || (self.chatApprovalCards && self.chatApprovalCards[reqId])) return;
                    if (!self.chatApprovalCards) self.chatApprovalCards = {};
                    self.chatApprovalCards[reqId] = true;
                    var isPermission = p.kind === 'permission';
                    var card = el('div', 'af-chat-approval');
                    card.dataset.reqId = reqId;
                    card.appendChild(el('div', 'af-chat-approval-title',
                        isPermission ? '🛡 权限不足，需要授权：' + (p.skill_code || '') : '🛡 工具调用需要批准：' + (p.skill_code || '')));
                    var grants = Array.isArray(p.missing_grants) ? p.missing_grants : [];
                    if (isPermission && grants.length) {
                        var grantsBox = el('div', 'af-chat-approval-grants', '授权范围（本会话级）：' + grants.join('　'));
                        card.appendChild(grantsBox);
                    }
                    var btnRow = el('div', 'af-chat-approval-actions');
                    var settle = function (decision, label) {
                        btnRow.querySelectorAll('button').forEach(function (x) { x.disabled = true; });
                        apiPost('/agent/api/v1/chat/tool-approval', { req_id: reqId, decision: decision }).then(function (res) {
                            if (res && res.success) {
                                card.classList.add('done');
                                card.textContent = '🛡 ' + label;
                            } else {
                                btnRow.querySelectorAll('button').forEach(function (x) { x.disabled = false; });
                                addProcLine('err', '审批提交失败：' + ((res && res.msg) || '未知错误'));
                            }
                        }).catch(function () {
                            btnRow.querySelectorAll('button').forEach(function (x) { x.disabled = false; });
                            addProcLine('err', '审批提交失败：网络错误');
                        });
                    };
                    [['approved', isPermission ? '授权一次' : '同意'], ['always', isPermission ? '本会话授权' : '始终允许'], ['denied', '拒绝']].forEach(function (spec) {
                        var btn = el('button', 'af-approval-btn', spec[1]);
                        btn.type = 'button';
                        btn.addEventListener('click', function () {
                            settle(spec[0], spec[1] === '拒绝' ? '已拒绝' : ('已' + spec[1]));
                        });
                        btnRow.appendChild(btn);
                    });
                    card.appendChild(btnRow);
                    self.$chatMsgs.appendChild(card);
                    self.$chatMsgs.scrollTop = self.$chatMsgs.scrollHeight;
                });
                stream.addEventListener('approval_result', function (event) {
                    var p = streamPayload(event);
                    addProcLine('info', '✓ 审批已处理');
                    // 引擎侧审批结果落地：按 req_id 锚点就地结算未决卡片（与本地点击结算幂等共存——
                    // 用户在本面板/其他入口之一先决时，另一侧到达只补终态不重复动作）
                    var rid = String((p && p.req_id) || '');
                    if (rid === '') return;
                    var decision = String((p && p.decision) || '');
                    var labels = { approved: '已允许', always: '已始终允许', denied: '已拒绝', timeout: '已超时' };
                    self.$chatMsgs.querySelectorAll('.af-chat-approval').forEach(function (c) {
                        if (c.dataset.reqId === rid && !c.classList.contains('done')) {
                            c.classList.add('done');
                            c.textContent = '🛡 ' + (labels[decision] || '审批已处理');
                        }
                    });
                });
                stream.addEventListener('recovery_unsafe', function () {
                    addProcLine('err', '⚠ 回合中断且结果不确定，请人工确认');
                });
                stream.addEventListener('event_backlog_limit', function () {
                    addProcLine('err', '⚠ 事件积压超限，过程展示可能不完整');
                });
                stream.addEventListener('chunk', function (event) {
                    var p = streamPayload(event);
                    var chunk = p.chunk || '';
                    if (!chunk) return;
                    if (!assistantEl) {
                        assistantEl = el('div', 'af-chat-msg assistant streaming');
                        self.$chatMsgs.appendChild(assistantEl);
                        // live 模式：气泡创建即登记（不等回合结束）——history 终态任何时点到达都能就地升格
                        if (self.chat.live) {
                            if (!self.chat.live.streamBubbles) self.chat.live.streamBubbles = [];
                            self.chat.live.streamBubbles.push(assistantEl);
                        }
                    }
                    assistantText += chunk;
                    assistantEl.textContent = assistantText;
                    self.$chatMsgs.scrollTop = self.$chatMsgs.scrollHeight;
                });
                stream.addEventListener('content_replace', function (event) {
                    // 校验回路改写正文：流式气泡原地替换为最终正文，
                    // 气泡内容与落库正文恒等 → history 增量同文去重即可闭环
                    var p = streamPayload(event);
                    if (p && p.content && assistantEl) {
                        assistantText = String(p.content);
                        assistantEl.textContent = assistantText;
                        self.$chatMsgs.scrollTop = self.$chatMsgs.scrollHeight;
                    }
                });
                stream.addEventListener('completed', function () { finish(); });
                stream.addEventListener('failed', function (event) {
                    var p = streamPayload(event);
                    turnFailed = true;
                    self.addChatMsg('system', '回合失败：' + (failureText(p) || '未知错误'));
                    finish();
                });
                stream.addEventListener('cancelled', function () { finish(); });
                stream.addEventListener('expired', function () { finish(); });
                stream.addEventListener('terminal', function () { finish(); });
                // 收尾幂等 + 失败态不补空占位（无条件注册，不依赖此刻 assistantEl 是否为空）：
                // ①失败回合「（无输出）」是噪音——失败行已说明原因，再补一个空气泡就是双气泡病灶；
                // ②finishedOnce 一次性守卫：failed / terminal / completed 可能先后都到，
                //   而 chunk 中途到达会把 assistantEl 填上，写成 `if (assistantEl === null)` 包住守卫
                //   时就不再包住后到的终态事件，同一个失败回合仍会收尾两次（重复渲染）。
                var origFinish = finish;
                var finishedOnce = false;
                finish = function () {
                    if (finishedOnce) return;
                    finishedOnce = true;
                    if (!assistantEl && !turnFailed) {
                        if (toolNotes.length) {
                            assistantEl = self.addChatMsg('assistant', toolNotes.join('\n'), '');
                        } else {
                            self.addChatMsg('assistant', '（无输出）', '');
                        }
                    }
                    origFinish();
                };
                return Promise.resolve(stream.start && stream.start());
            });
        }).catch(function (err) {
            self.addChatMsg('system', '发送失败：' + (err && err.message ? err.message : err));
            self.chat.busy = false;
            if (self.$chatSend) self.$chatSend.disabled = false;
        });
    };

    /* ---------- 运行直播：DB 轮询驱动节点状态 ----------
       流事件直播只覆盖「本窗口点运行」；定时任务/他会话触发/页面刷新后
       画布全黑。这里改为 DB 轮询：谁触发的运行都能在画布上看到节点流转。 */

    FlowApp.prototype.pollActiveRun = function () {
        var self = this;
        var fid = this.chat.flowId || this.flowId;
        if (!fid) return;
        if (document.visibilityState === 'hidden') return;
        apiGet(API + '/runs?flow_id=' + fid).then(function (res) {
            if (!res || !res.success || !res.data) return;
            var runs = (res.data && res.data.runs) || [];
            var active = null;
            for (var i = 0; i < runs.length; i++) {
                var st = String(runs[i].status || '');
                if (st === 'queued' || st === 'running' || st === 'awaiting_approval') { active = runs[i]; break; }
            }
            if (active) {
                var rid = parseInt(active.run_id, 10) || 0;
                if (rid && rid !== self._liveRunId) {
                    // 新运行接管：清掉上一轮终态
                    self.liveNodeInfo = {};
                    self.applyLiveNodes();
                }
                self._liveRunId = rid;
                // 新 run 已被 DB 轮询接管：解除重跑历史抑制（见 _runFlowExec）
                self._suppressHistoryPaint = false;
                self._liveActive = true;
                self._liveRunStatus = active.status;
                self.fetchLiveRunDetail();
                // BUG-79 重开接续：运行在进行中但本窗口没有事件通道
                // （页面重载/跨窗口/调度或智能体启动的运行）——旁观接入，
                // 日志/节点状态/运行过程面板实时渲染，停止按钮可用
                if (active.task_id && !self._activeStream) {
                    self._attachActiveRun(active.task_id);
                }
                return;
            }
            // 本窗口重跑后、新 run 行尚未落库的间隙期：
            // 不回画历史终态（否则用户看到的就是「还是上次留下的」闪烁），保持清空态等接管。
            if (self._suppressHistoryPaint) return;
            if (self._liveActive && self._liveRunId) {
                // 刚结束：抓一次终态后停（终态保留画布可见，不自动消失）
                self._liveActive = false;
                self.fetchLiveRunDetail();
                return;
            }
            // 无活动运行且画布未画过：画最近一次运行的终态作历史语境（一次性，静态不重复拉）
            var latest = runs[0];
            var latestId = latest ? (parseInt(latest.run_id, 10) || 0) : 0;
            if (latestId && self._liveRunId !== latestId) {
                self._liveRunId = latestId;
                self._liveRunStatus = String(latest.status || '');
                self.fetchLiveRunDetail();
            }
        });
    };

    FlowApp.prototype.fetchLiveRunDetail = function () {
        var self = this;
        var rid = this._liveRunId;
        if (!rid) return;
        apiGet(API + '/run?id=' + rid).then(function (res) {
            if (!res || !res.success || !res.data || !res.data.run) return;
            if (rid !== self._liveRunId) return; // 已切运行/流程
            self.paintLiveRun(res.data.run);
        });
    };

    FlowApp.prototype.paintLiveRun = function (run) {
        var info = {};
        (run.node_runs || []).forEach(function (nr) {
            if (!nr || !nr.node_key) return;
            info[nr.node_key] = {
                status: String(nr.status || ''),
                input_summary: String(nr.input_summary || ''),
                output: String(nr.output || ''),
                error: String(nr.error || ''),
                retry_count: parseInt(nr.retry_count, 10) || 0,
                started_time: parseInt(nr.started_time, 10) || 0,
                finished_time: parseInt(nr.finished_time, 10) || 0,
                duration_ms: parseInt(nr.duration_ms, 10) || 0,
                agent_code: String(nr.agent_code || ''),
            };
        });
        this.liveNodeInfo = info;
        this._liveRunStatus = String(run.status || this._liveRunStatus || '');
        this.applyLiveNodes();
    };

    /* live 行（收起态唯一正文行）文案：
       failed → ✗ 错误截 80 字（红色类），优先 node_run.error 列；
       done 有重试 → ↻n 前缀；running → ▶ 耗时前缀（同前）。
       任务摘要剥离最高指示八股头的逻辑不变。 */
    FlowApp.prototype.liveLineText = function (info) {
        var retryTag = (info.retry_count || 0) > 0 ? '↻' + info.retry_count + ' ' : '';
        // 失败行：错误信息优先（节点错误的唯一可见面，点击卡片可下钻完整错误）
        if (info.status === 'failed') {
            var err = (info.error || '').replace(/\s+/g, ' ').trim();
            // 剥掉「节点自宣阻塞：」包装前缀——该词无信息量且吃掉可见宽度，
            // 自宣阻塞的真实病因（资源/依赖/环境）必须直接露在卡面（R351 用户看不到阻塞原因定罪）
            err = err.replace(/^节点自宣阻塞：/, '阻塞：');
            // 继续剥模型输出里的 markdown/标题残渣（**加粗**、【节点阻塞】内层标记、换行八股），
            // 这些字符零信息量却把真正的病因挤出 140 字可见窗（R351 实证：病因被文件名清单+格式渣淹没）
            err = err.replace(/\*\*/g, '').replace(/【节点阻塞】\s*/g, '').replace(/^\s+/, '');
            err = err.replace(/[（(](mixkit|file|mp3)[^）)]{20,}[）)]/g, '（…）');
            if (!err) err = '执行失败（点击卡片查看异常详情）';
            if (err.length > 140) err = err.slice(0, 140) + '…';
            return '✗ ' + retryTag + err;
        }
        // 跳过【最高指示·总背景】八股头（每个节点都一样，无区分度）：
        // 优先从【本节点任务】起；无此标记则剥掉「最高指示…按流程既定目标执行」前缀块，
        // 露出节点专属内容（节点资料/上游交接等）；悬浮 title 仍是全文
        var rawInput = info.input_summary || '';
        var bi = rawInput.indexOf('【本节点任务】');
        var task;
        if (bi >= 0) {
            task = rawInput.slice(bi);
        } else {
            task = rawInput.replace(/^【最高指示[^】]*】[\s\S]*?按流程既定目标执行\s*/, '') || rawInput;
        }
        task = task.replace(/\s+/g, ' ').trim();
        if (task.length > 90) task = task.slice(0, 90) + '…';
        var prefix = '';
        if (info.status === 'running') {
            var secs = info.started_time ? Math.max(0, Math.round(Date.now() / 1000 - info.started_time)) : 0;
            var cost = secs >= 60 ? Math.floor(secs / 60) + 'm' + (secs % 60) + 's' : secs + 's';
            prefix = '▶ ' + cost + ' · ';
        } else if (info.status === 'done') {
            prefix = '✓ ' + retryTag + (info.duration_ms ? (info.duration_ms / 1000).toFixed(1) + 's · ' : '');
        } else if (info.status === 'pending') {
            return '… 排队等待';
        } else if (info.status === 'skipped') {
            return '— 已跳过';
        } else if (info.status === 'cancelled') {
            return '⊘ 已取消（协作停止，非执行失败）';
        }
        if (!task && info.status === 'done') {
            var out = (info.output || '').replace(/\s+/g, ' ').trim();
            if (out.length > 80) out = out.slice(0, 80) + '…';
            return prefix + (out || '完成');
        }
        return prefix + (task || '');
    };

    FlowApp.prototype.applyLiveNodes = function () {
        var self = this;
        if (!this.$world) return;
        this.$world.querySelectorAll('.af-nodebox').forEach(function (card) {
            var key = card.dataset.key;
            var info = self.liveNodeInfo[key];
            var liveEl = card.querySelector('.af-nodebox-live');
            // 同步新状态徽章（不依赖 info 是否存在——derive 已兜底，含 ↻/阻塞语义）
            self.updateNodeBadge(key);
            if (!info) {
                // 无直播数据：只清直播残留
                card.classList.remove('is-live-running');
                card.classList.remove('has-live');
                if (liveEl) liveEl.remove();
                return;
            }
            card.classList.toggle('is-live-running', info.status === 'running');
            var text = self.liveLineText(info);
            if (text) {
                if (!liveEl) {
                    liveEl = el('div', 'af-nodebox-live');
                    var head = card.querySelector('.af-nodebox-head');
                    if (head && head.nextSibling) card.insertBefore(liveEl, head.nextSibling);
                    else card.appendChild(liveEl);
                }
                liveEl.textContent = text;
                liveEl.className = 'af-nodebox-live st-' + info.status;
                liveEl.title = (info.error ? info.error + '\n\n' : '') + (info.input_summary || info.output || '');
                // live 行存在时隐藏静态 preview：运行时状态优先，避免双行噪音
                card.classList.add('has-live');
            } else {
                if (liveEl) liveEl.remove();
                card.classList.remove('has-live');
            }
        });
        // 连线 5 态着色同步
        this.drawEdges();
    };

    FlowApp.prototype.clearLiveNodes = function () {
        this.liveNodeInfo = {};
        this._liveRunId = 0;
        this._liveActive = false;
        this._liveRunStatus = '';
        this.applyLiveNodes();
    };

    /* ---------- 画布版本轮询：助手改了画布 → 自动/提示重载 ---------- */

    FlowApp.prototype.startVersionPoll = function () {
        var self = this;
        this.stopVersionPoll();
        this._pollTimer = setInterval(function () {
            self.checkFlowVersion(false);
            self.pollActiveRun();
        }, 4000);
    };

    FlowApp.prototype.stopVersionPoll = function () {
        if (this._pollTimer) { clearInterval(this._pollTimer); this._pollTimer = null; }
    };

    FlowApp.prototype.checkFlowVersion = function (force) {
        var self = this;
        var fid = this.chat.flowId || this.flowId;
        if (!fid) return;
        apiGet(API + '/flow?id=' + fid).then(function (res) {
            if (!res || !res.success || !res.data) return;
            // 异常徽标每轮轮询都刷新（异常不 bump 版本号，不能被版本判断拦截）
            self.applyAnomalyData(res.data.anomalies, res.data.locks);
            var f = res.data.flow;
            if (!f || (f.version || 0) <= (self.flowVersion || 0)) return;
            if (self.isDirty()) {
                self.showStaleBadge(f.version);
                return;
            }
            // 干净画布：静默重载，节点展开状态由 openFlow 保留
            self.openFlow(fid);
            if (self.$chatMsgs) {
                self.addChatMsg('system', '画布已更新至 v' + f.version);
            }
        });
    };

    window.AgentFlowModule = {
        mount: function (root) {
            if (!root || root.__agentFlowMounted) return;
            root.__agentFlowMounted = true;
            var inst = new FlowApp(root);
            // 调试句柄：验收/排障期读取实例状态（liveNodeInfo/_liveRunId 等），生产无副作用
            window.__afApp = inst;
        },
    };

    function boot() {
        document.querySelectorAll('[data-weline-load~="agentFlow"]').forEach(function (el) {
            window.AgentFlowModule.mount(el);
        });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
