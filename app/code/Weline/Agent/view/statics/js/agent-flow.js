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
    function el(tag, cls, text) {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text != null) n.textContent = text;
        return n;
    }
    function esc(s) {
        return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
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
    function svgEl(tag, attrs) {
        const n = document.createElementNS('http://www.w3.org/2000/svg', tag);
        if (attrs) Object.keys(attrs).forEach(function (k) { n.setAttribute(k, attrs[k]); });
        return n;
    }

    function FlowApp(root) {
        var self = this;
        this.root = root;
        this.roles = [];
        this.models = [];
        this.flows = [];
        this.flowId = 0;
        this.flowVersion = 0;
        this.nodes = []; // {node_key, role_id, prompt_override, label, x, y, expanded}
        this.running = false;
        this.nodeStatusEls = {};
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
        // 流程列表手风琴：flow_id → 展开态；产物抽屉：_delFlowId 当前展示的流程
        this._accOpen = {};
        this._delFlowId = 0;
        // 画布异常徽标：node_key → anomaly（文件锁 30min 双节点标记）；locks = 本流程持锁文件
        this.anomalies = {};
        this.nodeAnomalyEls = {};
        this.locks = [];

        this.$list = root.querySelector('#flowList');
        this.$flowFilter = root.querySelector('#flowFilter');
        this.$stage = root.querySelector('#flowNodes');
        this.$world = root.querySelector('#flowWorld');
        this.$edges = root.querySelector('#flowEdges');
        this.$empty = root.querySelector('#flowEmpty');
        this.$name = root.querySelector('#flowName');
        this.$desc = root.querySelector('#flowDesc');
        this.$status = root.querySelector('#flowStatus');
        this.$project = root.querySelector('#flowProject');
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

        root.querySelector('#flowNewBtn').addEventListener('click', function () {
            self.guardSwitch(function () { this.newFlow(); });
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
        this.$run.addEventListener('click', this.runFlow.bind(this));
        this.$list.addEventListener('click', this.onFlowClick.bind(this));
        if (this.$flowFilter) {
            this.$flowFilter.addEventListener('input', function () {
                self._flowFilter = (self.$flowFilter.value || '').trim().toLowerCase();
                self.renderFlowList();
            });
        }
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
        if (this.$chatWorkbench) this.$chatWorkbench.addEventListener('click', this.openChatWorkbench.bind(this));
        if (this.$canvasStale) this.$canvasStale.addEventListener('click', function () {
            if (this.flowId > 0) this.openFlow(this.flowId);
        }.bind(this));
        // 自动保存触发点：节点表单域（$world 内全部 input/change 冒泡）+ 顶栏名称/描述
        this.$world.addEventListener('input', this.queueAutoSave.bind(this));
        this.$world.addEventListener('change', this.queueAutoSave.bind(this));
        if (this.$name) this.$name.addEventListener('input', this.queueAutoSave.bind(this));
        if (this.$desc) this.$desc.addEventListener('input', this.queueAutoSave.bind(this));
        // 项目绑定同样自动落库：派单/节点任务依赖 project_id，不能等手动保存；
        // 项目切换还要重拉角色目录（项目私有角色随项目过滤）
        if (this.$project) this.$project.addEventListener('change', function () {
            self.queueAutoSave();
            self.loadRoles();
        });
        this.savedMetaSig = this.metaSig();

        this.init();
        try {
            var qs = new URLSearchParams(window.location.search);
            var shareToken = qs.get('share') || qs.get('share_token');
            if (shareToken) {
                // 分享链接落地：按令牌安装一份 draft 副本并打开
                var self2 = this;
                apiPost(API + '/import-url', { url: window.location.href }).then(function (res) {
                    if (res && res.success && res.data && res.data.flow_id) {
                        self2.init();
                        self2.guardSwitch(function () { this.openFlow(res.data.flow_id); });
                    } else {
                        alert((res && res.msg) || '分享流程安装失败');
                    }
                });
                return;
            }
            var fid = parseInt(qs.get('flow_id') || '0', 10);
            if (fid > 0) this.openFlow(fid);
        } catch (e) {}
    }

    /* ---------- 数据 ---------- */

    FlowApp.prototype.init = function () {
        var self = this;
        this.projects = [];
        Promise.all([
            apiGet(API + '/agents'),
            apiGet(API + '/flows'),
            apiGet(API + '/models'),
            apiGet('/agent/api/v1/project/projects'),
        ]).then(function (res) {
            var agentsRes = res[0], flowsRes = res[1], modelsRes = res[2], projectsRes = res[3];
            if (agentsRes && agentsRes.success) self.agents = (agentsRes.data && agentsRes.data.agents) || [];
            if (projectsRes && projectsRes.success) {
                self.projects = (projectsRes.data && (projectsRes.data.list || projectsRes.data.projects)) || [];
                self.fillProjectSelect();
            }
            if (modelsRes && modelsRes.success) {
                self.models = (modelsRes.data && modelsRes.data.models) || [];
                // 已渲染的节点模型选择器/画布会话选择器同步全量目录
                (self._wmpPickers || []).forEach(function (p) { try { p.refresh(self.models); } catch (e) {} });
                if (self.chatModelPicker) { try { self.chatModelPicker.refresh(self.models); } catch (e) {} }
            }
            if (flowsRes && flowsRes.success) {
                self.flows = (flowsRes.data && flowsRes.data.flows) || [];
                self.renderFlowList();
            }
            self.loadRoles();
        }).catch(function () {});
    };

    /* 角色目录按流程项目过滤：project_id=0 → 全局+全部项目私有；
       project_id>0 → 全局 + 该项目私有（私有角色不外泄） */
    FlowApp.prototype.loadRoles = function () {
        var self = this;
        var pid = this.$project ? (parseInt(this.$project.value, 10) || 0) : 0;
        return apiGet(API + '/roles?project_id=' + pid).then(function (res) {
            if (res && res.success) {
                self.roles = (res.data && res.data.roles) || [];
                // 已展开节点的角色下拉框重建（renderCanvas 保留 expanded 态）
                self.renderCanvas();
            }
        }).catch(function () {});
    };

    FlowApp.prototype.roleName = function (roleId) {
        var r = this.roles.find(function (x) { return x.role_id === roleId; });
        return r ? (r.name + ' (' + r.code + ')') : ('#' + roleId);
    };

    FlowApp.prototype.rolePrompt = function (roleId) {
        var r = this.roles.find(function (x) { return x.role_id === roleId; });
        return r ? (r.system_prompt || '') : '';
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
        var map = { draft: '草稿', active: '启用', disabled: '停用' };
        var s = this.$status.value || 'draft';
        // 附版本号，避免与状态下拉框显示完全重复
        var ver = this.flowVersion ? (' · v' + this.flowVersion) : '';
        this.$statusChip.textContent = (map[s] || s) + ver;
        this.$statusChip.dataset.s = s === 'active' ? 'active' : (s === 'disabled' ? 'disabled' : '');
    };

    FlowApp.prototype.projectName = function (pid) {
        if (!pid) return '未绑定项目';
        var p = (this.projects || []).find(function (x) { return (x.project_id || x.id) === pid; });
        return p ? (p.name || ('#' + pid)) : ('项目 #' + pid);
    };

    /* 流程列表按项目分组：组织→项目→流程，与「组织按项目维度」一致 */
    FlowApp.prototype.renderFlowList = function () {
        var self = this;
        this.$list.innerHTML = '';
        // 列表筛选：命中名称/描述/项目名/状态，命中时不分组截断（组头计数仍按过滤后显示）
        var kw = (this._flowFilter || '');
        var filtering = kw.length > 0;
        var flows = this.flows;
        if (filtering) {
            flows = flows.filter(function (f) {
                var hay = [
                    f.name || '', f.description || '', String(f.flow_id || ''),
                    f.status || '', self.projectName(parseInt(f.project_id, 10) || 0),
                ].join(' ').toLowerCase();
                return hay.indexOf(kw) >= 0;
            });
        }
        var groups = {};
        var order = [];
        flows.forEach(function (f) {
            var pid = parseInt(f.project_id, 10) || 0;
            if (!groups[pid]) { groups[pid] = []; order.push(pid); }
            groups[pid].push(f);
        });
        // 有绑定项目的在前，未绑定垫底
        order.sort(function (a, b) { return (a === 0 ? 1 : b === 0 ? -1 : a - b); });
        if (!order.length) {
            var empty = el('div', 'af-flow-meta', filtering ? '— 无匹配流程 —' : '暂无流程——点「新建流程」开始编排');
            this.$list.appendChild(empty);
            return;
        }
        // 同项目组内重名流程追加 #id 消歧（默认名「未命名流程」极易撞名）
        var nameCount = {};
        order.forEach(function (pid) {
            groups[pid].forEach(function (f) {
                var nm = f.name || '';
                nameCount[pid + '|' + nm] = (nameCount[pid + '|' + nm] || 0) + 1;
            });
        });
        order.forEach(function (pid) {
            var head = el('div', 'af-flow-group', (pid ? '📁 ' : '💬 ') + self.projectName(pid) + '（' + groups[pid].length + '）');
            self.$list.appendChild(head);
            groups[pid].forEach(function (f) {
                var fid = f.flow_id;
                var dup = (nameCount[pid + '|' + (f.name || '')] || 0) > 1;
                var st = f.stats || {};
                var item = el('div', 'af-flow-item'
                    + (fid === self.flowId ? ' active' : '')
                    + (self._accOpen[fid] ? ' open' : ''));
                item.dataset.flowId = fid;
                item.appendChild(el('div', null, (f.name || ('#' + fid)) + (dup ? ' ·#' + fid : '')));
                item.appendChild(el('div', 'af-flow-meta',
                    (f.status || '') + ' · v' + (f.version || 0) + ' · ' + (f.node_count || 0) + ' 节点'));
                // 统计行：运行次数/产物数可点击（展开运行记录 / 打开产物管理），tokens 与上次运行为纯展示
                var srow = el('div', 'af-flow-stats');
                srow.appendChild(self.statLink(fid, 'runs', st.run_count || 0, '运行'));
                srow.appendChild(el('span', null, '↓' + fmtTokens(st.total_tokens || 0) + ' tok'));
                srow.appendChild(self.statLink(fid, 'deliverables', st.deliverable_count || 0, '产物'));
                srow.appendChild(el('span', null, '上次 ' + (st.last_run_at ? fmtTimeAgo(st.last_run_at) : '—')));
                item.appendChild(srow);
                var delBtn = el('span', 'af-flow-del', '✕');
                delBtn.title = '删除流程';
                delBtn.dataset.flowId = fid;
                delBtn.dataset.flowName = f.name || ('#' + fid);
                item.appendChild(delBtn);
                item.appendChild(el('div', 'af-acc-caret', '▸'));
                var acc = el('div', 'af-flow-acc');
                acc.dataset.flowId = fid;
                if (self._accOpen[fid]) self.fillAccRuns(fid, acc);
                item.appendChild(acc);
                self.$list.appendChild(item);
            });
        });
    };

    /* 切换流程前先冲刷自动保存：防抖窗口内（800ms）的编辑不得丢失 */
    FlowApp.prototype.guardSwitch = function (fn) {
        var self = this;
        this.flushAutoSave().then(function () { fn.call(self); });
    };

    /* 统计数字链接：运行→展开手风琴，产物→打开产物管理抽屉 */
    FlowApp.prototype.statLink = function (fid, act, num, label) {
        var a = el('span', 'af-stat-link', label + ' ' + (parseInt(num, 10) || 0));
        a.dataset.flowId = fid;
        a.dataset.act = act;
        return a;
    };

    FlowApp.prototype.onFlowClick = function (e) {
        // 删除按钮：带资产选择弹层，不触发流程切换
        var delBtn = e.target.closest('.af-flow-del');
        if (delBtn) {
            e.stopPropagation();
            this.askFlowDeleteAssets(parseInt(delBtn.dataset.flowId, 10) || 0, delBtn.dataset.flowName || '');
            return;
        }
        // 统计数字：运行→手风琴，产物→产物抽屉
        var statLink = e.target.closest('.af-stat-link');
        if (statLink) {
            e.stopPropagation();
            var sfid = parseInt(statLink.dataset.flowId, 10) || 0;
            if (statLink.dataset.act === 'deliverables') {
                this.openDeliverablesFor(sfid);
            } else {
                this.toggleFlowAcc(sfid);
            }
            return;
        }
        // 展开箭头：切换手风琴（当前激活流程也允许展开/收起）
        var caret = e.target.closest('.af-acc-caret');
        if (caret) {
            var cItem = caret.closest('.af-flow-item');
            if (cItem) {
                e.stopPropagation();
                this.toggleFlowAcc(parseInt(cItem.dataset.flowId, 10) || 0);
            }
            return;
        }
        // 手风琴区域内点击（运行记录/按钮）不触发流程切换
        if (e.target.closest('.af-flow-acc')) return;
        var item = e.target.closest('.af-flow-item');
        if (!item) return;
        var fid = parseInt(item.dataset.flowId, 10) || 0;
        if (fid === this.flowId) return;
        this.guardSwitch(function () { this.openFlow(fid); });
    };

    /* ---------- 流程列表手风琴：异步加载该流程运行记录 ---------- */

    FlowApp.prototype.toggleFlowAcc = function (fid) {
        if (!fid) return;
        this._accOpen[fid] = !this._accOpen[fid];
        this.renderFlowList();
        if (this._accOpen[fid]) {
            var item = this.$list.querySelector('.af-flow-item[data-flow-id="' + fid + '"]');
            if (item && item.scrollIntoView) item.scrollIntoView({ block: 'nearest' });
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
            var hasLive = false;
            runs.slice(0, 20).forEach(function (r) {
                if (['queued', 'running', 'awaiting_approval'].indexOf(r.status) >= 0) hasLive = true;
                accEl.appendChild(self.runRow(r));
            });
            if (hasLive) self.refreshAccSoon(fid);
        });
    };

    /* 有进行中 run 的手风琴 6s 后自动刷新一次（收起即停） */
    FlowApp.prototype.refreshAccSoon = function (fid) {
        var self = this;
        setTimeout(function () {
            if (!self._accOpen[fid]) return;
            var acc = self.$list.querySelector('.af-flow-acc[data-flow-id="' + fid + '"]');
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
        top.appendChild(el('span', null, '#' + r.run_id + ' ' + esc(r.status)));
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
            self.flowId = f.flow_id;
            self.flowVersion = f.version;
            self.projectId = parseInt(f.project_id, 10) || 0;
            if (self.$project) self.$project.value = String(self.projectId);
            self.$name.value = f.name || '';
            self.$desc.value = f.description || '';
            self.$status.value = f.status || 'draft';
            self.renderStatusChip();
            self.$meta.textContent = 'v' + f.version;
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
                    label: n.label || '',
                    inspect_interval: parseInt(n.inspect_interval, 10) || 0,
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
            self.renderFlowList();
            self.loadRuns();
            self.loadRoles();
            self.hideStaleBadge();
        });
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
        this.anomalies = {};
        this.locks = [];
        this.hideLog();
        this.hideStaleBadge();
        this.renderCanvas();
        this.renderFlowList();
        this.$runs.innerHTML = '';
        this.$runs.style.display = 'none';
        this.loadRoles();
    };

    /* ---------- 布局 ---------- */

    FlowApp.prototype.ensurePositions = function () {
        var need = this.nodes.some(function (n) { return n.x === null || n.x === undefined || n.y === null || n.y === undefined; });
        if (need) this.autoLayout(true);
    };

    FlowApp.prototype.autoLayout = function (silent) {
        // 水平链式：每行最多 4 个，蛇形换行
        var perRow = 4;
        this.nodes.forEach(function (n, i) {
            var row = Math.floor(i / perRow);
            var col = i % perRow;
            var dir = row % 2 === 1 ? (perRow - 1 - col) : col; // 蛇形
            n.x = WORLD_PAD + dir * (NODE_W + NODE_GAP_X);
            n.y = WORLD_PAD + row * 240;
            n.expanded = false;
        });
        if (!silent) {
            this.renderCanvas();
            this.queueAutoSave(true);
        }
    };

    FlowApp.prototype.nodeBox = function (n) {
        var card = document.querySelector('.af-nodebox[data-key="' + n.node_key + '"]');
        if (!card) return null;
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
        this.nodeStatusEls = {};
        if (this.$edges) {
            while (this.$edges.firstChild) this.$edges.removeChild(this.$edges.firstChild);
        }
        if (this.$empty) this.$empty.style.display = this.nodes.length ? 'none' : '';
        this.updateRunBtn();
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
            return;
        }

        // 世界尺寸
        var maxX = 0, maxY = 0;
        this.nodes.forEach(function (n) {
            maxX = Math.max(maxX, (n.x || 0) + NODE_W + 160);
            maxY = Math.max(maxY, (n.y || 0) + 320);
        });
        this.sizeWorld(maxX + WORLD_PAD, maxY + WORLD_PAD);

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
    };

    FlowApp.prototype.sizeWorld = function (w, h) {
        this.$world.style.width = Math.max(w, 600) + 'px';
        this.$world.style.height = Math.max(h, 240) + 'px';
        if (this.$edges) {
            this.$edges.setAttribute('width', Math.max(w, 600));
            this.$edges.setAttribute('height', Math.max(h, 240));
            this.$edges.style.width = Math.max(w, 600) + 'px';
            this.$edges.style.height = Math.max(h, 240) + 'px';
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

        for (var i = 0; i < this.nodes.length - 1; i++) {
            var a = this.nodeBox(this.nodes[i]);
            var b = this.nodeBox(this.nodes[i + 1]);
            if (!a || !b) continue;
            var x1 = a.x + a.w, y1 = a.y + a.h / 2;
            var x2 = b.x, y2 = b.y + b.h / 2;
            var dx = Math.max(40, (x2 - x1) / 2);
            var d = 'M ' + x1 + ' ' + y1 + ' C ' + (x1 + dx) + ' ' + y1 + ', ' + (x2 - dx) + ' ' + y2 + ', ' + x2 + ' ' + y2;
            this.$edges.appendChild(svgEl('path', {
                d: d, fill: 'none', stroke: '#6b655c', 'stroke-width': '1.5',
                'marker-start': 'url(#afArrowBack)', 'marker-end': 'url(#afArrow)',
            }));
        }
    };

    /* ---------- 节点卡片 ---------- */

    FlowApp.prototype.buildNodeCard = function (node, idx) {
        var self = this;
        var card = el('div', 'af-nodebox' + (node.expanded ? ' is-open' : ''));
        card.dataset.key = node.node_key;
        card.dataset.idx = idx;

        // 头部（收起/展开共用）：序号 + 名称 + 状态 + 折叠箭头
        var head = el('div', 'af-nodebox-head');
        head.appendChild(el('span', 'af-nodebox-idx', String(idx + 1)));
        var title = el('span', 'af-nodebox-title',
            this.nodeTitle(node, idx));
        head.appendChild(title);
        var status = el('span', 'af-nodebox-status');
        this.nodeStatusEls[node.node_key] = status;
        head.appendChild(status);
        // 文件锁异常徽标（30min 双节点标记）：⚠ + 悬浮详情
        var anomalyBadge = el('span', 'af-node-anomaly');
        this.nodeAnomalyEls[node.node_key] = anomalyBadge;
        head.appendChild(anomalyBadge);
        this.paintNodeAnomaly(node.node_key);
        head.appendChild(el('span', 'af-nodebox-caret', node.expanded ? '▾' : '▸'));
        card.appendChild(head);

        // 收起态：提示词预览 / 子流程标识
        if (!node.expanded) {
            var preview;
            if (node.node_type === 'flow') {
                preview = node.flow_id ? ('子流程：' + this.flowName(node.flow_id)) : '点击展开配置子流程';
            } else {
                preview = (node.prompt_override || '').trim()
                    || (node.role_id ? '使用角色默认提示词' : '点击展开配置');
            }
            var pv = el('div', 'af-nodebox-preview',
                preview.slice(0, 60) + (preview.length > 60 ? '…' : ''));
            pv.title = preview + '（点击卡片展开/收起）';
            card.appendChild(pv);
        } else {
            this.buildNodeForm(card, node, idx);
        }
        return card;
    };

    FlowApp.prototype.buildNodeForm = function (card, node, idx) {
        var self = this;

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
        });
        sel.addEventListener('click', function (e) { e.stopPropagation(); });
        roleField.appendChild(sel);
        card.appendChild(roleField);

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

        var intervalField = el('div', 'af-field');
        intervalField.appendChild(el('label', null, '巡检间隔（分钟，0=不巡检）'));
        var intervalInput = document.createElement('input');
        intervalInput.type = 'number';
        intervalInput.min = '0';
        intervalInput.step = '1';
        intervalInput.placeholder = '0';
        intervalInput.value = node.inspect_interval ? Math.round(node.inspect_interval / 60) : '';
        intervalInput.addEventListener('input', function () {
            var m = parseInt(intervalInput.value, 10);
            node.inspect_interval = isNaN(m) || m < 0 ? 0 : Math.min(43200, m) * 60;
        });
        intervalInput.addEventListener('click', function (e) { e.stopPropagation(); });
        intervalInput.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
        intervalField.appendChild(intervalInput);
        card.appendChild(intervalField);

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
            if (!window.confirm('删除节点「' + label + '」？删除后将自动保存。')) return;
            self.nodes.splice(idx, 1);
            self.renderCanvas();
            self.queueAutoSave(true);
        });
        ops.appendChild(up); ops.appendChild(down); ops.appendChild(del);
        card.appendChild(ops);

        /* ---- 节点 AI 操作：提示词优化 / 节点助手 / 角色对话 / 快捷派单 ---- */
        var aiOps = el('div', 'af-node-ai');
        var stop = function (e) { e.stopPropagation(); };

        // 节点助手：flow_builder 会话，scope=本节点+下游（需已保存流程）
        var assistBtn = el('button', 'af-ai-assist', '🧭 节点助手');
        assistBtn.type = 'button';
        assistBtn.title = '节点助手：可调整本节点及其下游节点';
        assistBtn.addEventListener('click', function (e) {
            stop(e);
            self.openNodeAssist(node);
        });
        aiOps.appendChild(assistBtn);

        if (node.node_type !== 'flow') {
            // 与节点角色直接对话（task 会话：角色本人 + 节点上下文注入）
            var chatBtn = el('button', null, '💬 角色对话');
            chatBtn.type = 'button';
            chatBtn.title = '与该节点绑定的角色助手聊天';
            chatBtn.addEventListener('click', function (e) {
                stop(e);
                self.openNodeTaskChat(node);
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
            var optBtn = el('button', 'af-ai-opt', '✨ 优化提示词');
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
            alert(self.flowId > 0
                ? '画布保存失败，请重试后再使用节点 AI 功能'
                : '请先保存流程，再使用节点 AI 功能');
        });
    };

    FlowApp.prototype.openNodeAssist = function (node) {
        var self = this;
        this.requireSavedFlow(function () {
            self.openCanvasChat('assist', node.node_key, {});
        });
    };

    FlowApp.prototype.openNodeTaskChat = function (node) {
        if (!node.role_id) { alert('节点未绑定角色'); return; }
        var self = this;
        this.requireSavedFlow(function () {
            self.openCanvasChat('task', node.node_key, {});
        });
    };

    /**
     * 节点动作抽屉：派单/优化提示词共用右侧会话面板，但不建服务端会话——
     * sessionId=0，sendChat 按 mode 分流到一次性动作接口，结果以消息形式回显。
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
        this.addChatMsg('system', mode === 'dispatch'
            ? '向「' + label + '」下达任务：输入需求后点击发送派单（作为 AgentTask 执行）'
            : '优化「' + label + '」的提示词：输入优化要求后点击发送；留空发送 = 全面优化');
    };

    FlowApp.prototype.openNodeDispatch = function (node) {
        if (!node.role_id) { alert('节点未绑定角色'); return; }
        var self = this;
        this.requireSavedFlow(function () {
            self.openNodeActionChat('dispatch', node);
        });
    };

    FlowApp.prototype.openNodeOptimize = function (node) {
        var self = this;
        this.requireSavedFlow(function () {
            self.openNodeActionChat('optimize', node);
        });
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
            var title = card.querySelector('.af-nodebox-title');
            if (title) title.textContent = this.nodeTitle(node, idx);
        }
    };

    /* ---------- 拖拽 ---------- */

    FlowApp.prototype.bindNodeDrag = function (card, node) {
        var self = this;
        var startX = 0, startY = 0, origX = 0, origY = 0, dragging = false, moved = false;

        var onMove = function (e) {
            if (!dragging) return;
            var dx = e.clientX - startX, dy = e.clientY - startY;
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
                // 视为点击：折叠/展开
                node.expanded = !node.expanded;
                self.renderCanvas();
            } else {
                self.queueAutoSave(true); // 坐标变更落库
            }
        };
        card.addEventListener('pointerdown', function (e) {
            if (e.button !== 0) return;
            // 表单控件不触发拖拽/折叠
            if (e.target.closest('select,textarea,input,button,.af-field,.af-node-ops')) return;
            startX = e.clientX; startY = e.clientY;
            origX = node.x || 0; origY = node.y || 0;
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

    /* ---------- 操作 ---------- */

    FlowApp.prototype.addNode = function () {
        var n = {
            node_key: 'node_' + Date.now().toString(36),
            node_type: 'role',
            role_id: 0,
            flow_id: 0,
            agent_code: '',
            prompt_override: '',
            model_code: '',
            label: '',
            inspect_interval: 0,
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
    };

    FlowApp.prototype.moveNode = function (idx, dir) {
        var j = idx + dir;
        if (j < 0 || j >= this.nodes.length) return;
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
                label: n.label || '',
                inspect_interval: n.inspect_interval || 0,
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
        if (!name) { alert('请填写流程名称'); return; }
        if (!this.nodes.length) { alert('请至少添加一个节点'); return; }
        for (var i = 0; i < this.nodes.length; i++) {
            var nd = this.nodes[i];
            if (nd.node_type === 'flow' ? !nd.flow_id : !nd.role_id) {
                alert('节点 ' + (i + 1) + (nd.node_type === 'flow' ? ' 未选择子流程' : ' 未选择角色'));
                return;
            }
        }
        apiPost(API + '/save', {
            flow_id: this.flowId || undefined,
            project_id: this.$project ? (parseInt(this.$project.value, 10) || 0) : 0,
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
                alert((res && res.msg) || '保存失败');
            }
        });
    };

    /* ---------- 体检 / AI 生成 ---------- */

    FlowApp.prototype.lintFlow = function () {
        var self = this;
        if (!this.nodes.length) { alert('画布为空，无需体检'); return; }
        apiPost(API + '/lint', {
            graph: this.buildGraph(),
            flow_id: this.flowId || undefined,
        }).then(function (res) {
            if (!res || !res.success || !res.data) {
                alert((res && res.msg) || '体检失败');
                return;
            }
            var issues = res.data.issues || [];
            var errs = res.data.error_count || 0;
            var warns = res.data.warning_count || 0;
            if (!issues.length) {
                alert('体检通过：未发现结构/连线问题');
                return;
            }
            var lines = issues.map(function (i) {
                return '[' + (i.level === 'error' ? '错误' : '警告') + '] ' + (i.message || '');
            });
            alert('体检结果：' + errs + ' 错误 / ' + warns + ' 警告\n\n' + lines.join('\n'));
            self.showLog();
            self.logLine('【流程体检】' + errs + ' 错误 / ' + warns + ' 警告', errs ? 'err' : 'warn');
            issues.forEach(function (i) {
                self.logLine('[' + i.level + '] ' + (i.message || ''), i.level === 'error' ? 'err' : 'warn');
            });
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
                alert('画布有未保存的节点，请先「保存」再用 AI 助手编排');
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
                self.renderFlowList();
            }
        });
    };

    FlowApp.prototype.loadRuns = function () {
        var self = this;
        if (!this.flowId) { this.$runs.innerHTML = ''; this.$runs.style.display = 'none'; return; }
        apiGet(API + '/runs?flow_id=' + this.flowId).then(function (res) {
            if (!res || !res.success) return;
            var runs = (res.data && res.data.runs) || [];
            self.$runs.innerHTML = '';
            self.$runs.style.display = runs.length ? '' : 'none';
            runs.slice(0, 12).forEach(function (r) {
                var chip = el('span', 'af-run-chip', '');
                chip.dataset.runId = r.run_id;
                var dot = el('span', 'st-' + esc(r.status), '●');
                chip.appendChild(dot);
                chip.appendChild(document.createTextNode(
                    ' #' + r.run_id + ' ' + esc(r.status) + ' · ' +
                    new Date((r.created_time || 0) * 1000).toLocaleString() +
                    ' · ' + esc((r.input_text || '').slice(0, 30))));
                self.$runs.appendChild(chip);
            });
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
            self.showLog('');
            self.logLine('运行 #' + run.run_id + ' · ' + run.status, 'info');
            (run.node_runs || []).forEach(function (nr) {
                var cls = nr.status === 'done' ? 'ok' : (nr.status === 'failed' ? 'err' : 'warn');
                self.logLine('— ' + nr.node_key + ' [' + nr.status + '] ' + (nr.duration_ms || 0) + 'ms', cls);
                if (nr.output) self.logLine(nr.output.slice(0, 800), '');
            });
            if (run.result && run.result.output) {
                self.logLine('【最终输出】', 'info');
                self.logLine(run.result.output, '');
            }
            self.$log.scrollTop = self.$log.scrollHeight;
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
    FlowApp.prototype.openDeliverablesFor = function (fid) {
        fid = parseInt(fid, 10) || 0;
        if (fid <= 0) { alert('请先选择一个流程'); return; }
        this._delFlowId = fid;
        var f = null;
        (this.flows || []).forEach(function (x) { if (x.flow_id === fid) f = x; });
        if (this.$delTitle) this.$delTitle.textContent = '产物管理 · ' + (f ? (f.name || ('#' + fid)) : ('#' + fid));
        if (this.$del) this.$del.classList.add('open');
        this.loadDeliverables(fid);
    };

    FlowApp.prototype.closeDeliverables = function () {
        if (this.$del) this.$del.classList.remove('open');
    };

    FlowApp.prototype.loadDeliverables = function (fid) {
        var self = this;
        if (!this.$delList) return;
        this.$delList.innerHTML = '';
        this.$delList.appendChild(el('div', 'af-del-empty', '加载中…'));
        if (this.$delSub) this.$delSub.textContent = '';
        apiGet(API + '/deliverables?flow_id=' + fid + '&limit=100').then(function (res) {
            if (self._delFlowId !== fid) return; // 已切换流程
            self.$delList.innerHTML = '';
            var items = (res && res.data && res.data.deliverables) || [];
            if (!items.length) {
                self.$delList.appendChild(el('div', 'af-del-empty', '该流程暂无产物——运行流程后节点产出会自动登记到这里'));
                return;
            }
            if (self.$delSub) self.$delSub.textContent = items.length + ' 项';
            items.forEach(function (d) { self.$delList.appendChild(self.deliverableItem(d)); });
        });
    };

    FlowApp.prototype.deliverableItem = function (d) {
        var item = el('div', 'af-del-item');
        var top = el('div', 'af-del-top');
        top.appendChild(el('span', 'af-del-name', d.name || ('#' + d.deliverable_id)));
        top.appendChild(el('span', 'af-del-badge', 'v' + String(d.version || '1').replace(/^v/i, '')));
        if (d.status) top.appendChild(el('span', 'af-del-badge st-' + esc(d.status), esc(d.status)));
        // 孤儿产物：来源会话/流程已被删除但用户选择保留——徽标提示便于后续管理
        if (parseInt(d.origin_deleted_at, 10) > 0) {
            var originKind = d.origin_type === 'flow' ? '流程' : '会话';
            var badge = el('span', 'af-del-badge af-flow-origin', '来源:' + originKind + '「' + esc(d.origin_label || '?') + '」已删');
            badge.title = '来源' + originKind + '已删除，本产物为保留快照，可在后台交付物台账继续管理';
            top.appendChild(badge);
        }
        item.appendChild(top);
        var meta = [];
        if (d.type) meta.push(esc(d.type));
        meta.push('run#' + (d.run_id || 0) + (d.node_key ? ' · ' + esc(d.node_key) : ''));
        meta.push(fmtTimeAgo(d.created_time));
        item.appendChild(el('div', 'af-del-meta', meta.join(' · ')));
        if (d.url) {
            var a = el('a', 'af-del-link', d.url);
            a.href = d.url; a.target = '_blank'; a.rel = 'noopener';
            item.appendChild(a);
        } else if (d.path) {
            item.appendChild(el('div', 'af-del-meta af-del-src', esc(d.path)));
        }
        if (d.content) {
            var det = el('details', null, '');
            det.appendChild(el('summary', null, '查看内容'));
            det.appendChild(el('div', 'af-del-content', d.content));
            item.appendChild(det);
        }
        return item;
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

    FlowApp.prototype.setNodeStatus = function (nodeKey, state) {
        var badge = this.nodeStatusEls[nodeKey];
        if (!badge) return;
        var map = { running: '运行中', done: '完成', error: '失败' };
        badge.textContent = map[state] || '';
        badge.className = 'af-nodebox-status' + (state === 'running' ? ' run' : state === 'done' ? ' done' : state === 'error' ? ' err' : '');
    };

    /* ---------- 节点异常徽标（文件锁 30min 双节点标记） ---------- */

    FlowApp.prototype.applyAnomalyData = function (anomalies, locks) {
        var map = {};
        (anomalies || []).forEach(function (a) {
            if (a && a.node_key) map[a.node_key] = a;
        });
        this.anomalies = map;
        this.locks = locks || [];
        var self = this;
        Object.keys(this.nodeAnomalyEls).forEach(function (k) { self.paintNodeAnomaly(k); });
    };

    FlowApp.prototype.paintNodeAnomaly = function (nodeKey) {
        var badge = this.nodeAnomalyEls[nodeKey];
        if (!badge) return;
        var a = this.anomalies[nodeKey];
        if (!a) {
            badge.textContent = '';
            badge.className = 'af-node-anomaly';
            badge.removeAttribute('title');
            return;
        }
        var d = a.detail || {};
        var waitedMin = d.waited_seconds ? Math.round(d.waited_seconds / 60) : 0;
        badge.textContent = '⚠ 异常';
        badge.className = 'af-node-anomaly on';
        badge.title = '文件锁等待异常'
            + (waitedMin ? '（已等约 ' + waitedMin + ' 分钟）' : '')
            + (d.path ? '\n文件：' + d.path : '')
            + (d.side === 'holder' ? '\n角色：持锁方（对方长时间未释放）' : '\n角色：等待方（等待超时）');
    };

    /* ---------- 流程复制 / 导出 / 导入（分享） ---------- */

    FlowApp.prototype.duplicateFlow = function () {
        var self = this;
        if (!this.flowId) { alert('请先选择一个流程'); return; }
        apiPost(API + '/duplicate', { flow_id: this.flowId }).then(function (res) {
            if (!res || !res.success) { alert((res && res.msg) || '复制失败'); return; }
            self.init();
            if (res.data && res.data.flow_id) self.guardSwitch(function () { this.openFlow(res.data.flow_id); });
        });
    };

    FlowApp.prototype.exportFlow = function () {
        var self = this;
        if (!this.flowId) { alert('请先选择一个流程'); return; }
        apiGet(API + '/export?id=' + this.flowId).then(function (res) {
            if (!res || !res.success || !res.data) { alert((res && res.msg) || '导出失败'); return; }
            var blob = new Blob([JSON.stringify(res.data, null, 2)], { type: 'application/json' });
            var a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = (self.$name.value || ('flow_' + self.flowId)) + '.flow.json';
            document.body.appendChild(a);
            a.click();
            setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
        });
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
                    alert('文件不是合法 JSON');
                    return;
                }
                apiPost(API + '/import', payload).then(function (res) {
                    if (!res || !res.success) { alert((res && res.msg) || '导入失败'); return; }
                    self.init();
                    if (res.data && res.data.flow_id) self.guardSwitch(function () { this.openFlow(res.data.flow_id); });
                });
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
        var pop = document.createElement('div');
        pop.id = 'af-del-assets-pop';
        pop.style.cssText = 'position:fixed;z-index:120;left:50%;top:30%;transform:translateX(-50%);width:360px;padding:14px;'
            + 'background:var(--af-bg-panel,#1e1e24);border:1px solid var(--af-border,#3a3a44);border-radius:12px;'
            + 'box-shadow:0 12px 40px rgba(0,0,0,.35);color:var(--af-text,#e6e6ea);font-size:13px;';
        pop.innerHTML =
            '<div style="font-size:14px;font-weight:600;margin-bottom:8px">删除流程「' + esc(fname) + '」</div>' +
            '<div style="font-size:12.5px;opacity:.8;margin-bottom:10px">流程定义与全部运行记录将删除（不可恢复）。该流程产出的关联产物如何处理？</div>' +
            '<label style="display:flex;align-items:flex-start;gap:8px;font-size:12.5px;cursor:pointer;margin-bottom:6px">' +
            '<input type="checkbox" id="af-del-assets-cb" style="margin-top:2px">' +
            '<span>同时删除关联产物（不可恢复）<br><span style="opacity:.65;font-size:11.5px">不勾选=保留产物，并在产物台账标记来源便于以后管理</span></span>' +
            '</label>' +
            '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px">' +
            '<button type="button" id="af-del-assets-cancel" style="padding:5px 14px;border-radius:7px;border:1px solid var(--af-border,#3a3a44);background:transparent;color:inherit;cursor:pointer;font-size:12.5px">取消</button>' +
            '<button type="button" id="af-del-assets-ok" style="padding:5px 14px;border-radius:7px;border:none;background:#c0564a;color:#fff;cursor:pointer;font-size:12.5px">删除流程</button>' +
            '</div>';
        document.body.appendChild(pop);
        var close = function () { pop.remove(); };
        pop.querySelector('#af-del-assets-cancel').addEventListener('click', close);
        pop.querySelector('#af-del-assets-ok').addEventListener('click', function () {
            var cb = pop.querySelector('#af-del-assets-cb');
            var withAssets = !!(cb && cb.checked);
            close();
            self.deleteFlow(fid, withAssets);
        });
    };

    FlowApp.prototype.deleteFlow = function (fid, withAssets) {
        var self = this;
        apiPost(API + '/delete', { flow_id: fid, with_assets: withAssets ? 1 : 0 }).then(function (res) {
            if (!res || !res.success) { alert((res && res.msg) || '删除失败'); return; }
            var a = (res.data && res.data.assets) || {};
            alert('流程已删除（产物删 ' + (a.deleted || 0) + ' / 保留标记 ' + (a.orphaned || 0) + '）');
            if (fid === self.flowId) {
                self.flowId = 0;
            }
            self.init();
        });
    };

    /* ---------- 分享 / URL 安装 ---------- */

    FlowApp.prototype.shareFlow = function () {
        var self = this;
        if (!this.flowId) { alert('请先选择一个流程'); return; }
        apiPost(API + '/share', { flow_id: this.flowId }).then(function (res) {
            if (!res || !res.success || !res.data) { alert((res && res.msg) || '分享失败'); return; }
            var path = res.data.install_url || (window.location.pathname + '?share=' + res.data.share_token);
            var url = window.location.origin + path;
            var done = function () { alert('分享链接已生成并复制：\n' + url + '\n\n打开该链接的用户将安装一份草稿副本。'); };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(url).then(done, done);
            } else {
                var ta = document.createElement('textarea');
                ta.value = url;
                document.body.appendChild(ta);
                ta.select();
                try { document.execCommand('copy'); } catch (e) {}
                ta.remove();
                done();
            }
        });
    };

    FlowApp.prototype.installFromUrl = function () {
        var self = this;
        var url = window.prompt('粘贴流程链接或 .flow.json 地址：\n（支持本站分享链接，或任意 http(s) JSON 地址）', '');
        if (!url) return;
        url = String(url).trim();
        if (!url) return;
        apiPost(API + '/import-url', { url: url }).then(function (res) {
            if (!res || !res.success) { alert((res && res.msg) || '安装失败'); return; }
            self.init();
            if (res.data && res.data.flow_id) self.guardSwitch(function () { this.openFlow(res.data.flow_id); });
        });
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

    FlowApp.prototype.runFlow = function () {
        var self = this;
        var inputText = (this.$input.value || '').trim();
        if (!inputText) { alert('请输入需求'); return; }
        if (this.running) return;
        // 先冲刷画布自动保存：新建流程/未落库改动先持久化，flowId 才有效
        this.flushAutoSave().then(function () {
            if (!self.flowId) { alert('请先保存流程'); return; }
            self._runFlowExec(inputText);
        });
    };

    FlowApp.prototype._runFlowExec = function (inputText) {
        var self = this;

        var apiPromise;
        try {
            apiPromise = (window.WelineApiModule && window.WelineApiModule.resource)
                ? Promise.resolve(window.WelineApiModule)
                : (window.Weline && typeof window.Weline.load === 'function'
                    ? window.Weline.load('api') : Promise.reject(new Error('API client unavailable')));
        } catch (e) {
            alert('API client unavailable');
            return;
        }

        this.running = true;
        this.$run.disabled = true;
        this.$run.textContent = '运行中…';
        this.showLog();
        this.logLine('启动流程运行…', 'info');
        this.nodes.forEach(function (n) { self.setNodeStatus(n.node_key, ''); });

        apiPromise.then(function (api) {
            return api.resource('runtime_task').start({
                type_code: 'agent.flow_run',
                input: {
                    flow_id: self.flowId,
                    input_text: inputText,
                    request_id: 'flow_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 10),
                },
            }, { silent: true });
        }).then(function (task) {
            var handle = task && typeof task === 'object' ? task : null;
            if (!handle || typeof handle.task_id !== 'string' || typeof handle.lease_id !== 'string'
                || typeof handle.stream_channel !== 'string') {
                self.logLine('(任务启动响应无效，运行记录见下方列表)', 'warn');
                self.finishRun();
                return;
            }
            return apiPromise.then(function (api) {
                // 节点回合事件全量订阅：node_*/sub_node_* 前缀 + 顶层流程事件，
                // 与后端 FlowRunner 'node_'+type / 'sub_'+type 转发一一对应，
                // 任何事件都不允许被前端丢弃
                var NODE_PROC = [
                    'agent_info', 'tool_call', 'tool_result', 'tool_request',
                    'iteration', 'agent_status', 'team_dispatch', 'mention_reply',
                    'goal_round', 'approval_request', 'approval_result',
                ];
                var eventNames = [
                    'flow_start', 'flow_done', 'node_start', 'node_done', 'node_error',
                    'sub_flow_done', 'attempt_reset',
                    'completed', 'failed', 'cancelled', 'expired',
                    'recovery_unsafe', 'event_backlog_limit', 'terminal',
                ];
                ['node_', 'sub_node_'].forEach(function (pre) {
                    NODE_PROC.forEach(function (k) { eventNames.push(pre + k); });
                    eventNames.push(pre + 'chunk', pre + 'thinking');
                });
                var stream = api.createStream(handle.stream_channel, {
                    task_id: handle.task_id,
                    lease_id: handle.lease_id,
                }, {
                    eventTypes: eventNames,
                    storageKey: 'agent-flow:' + handle.task_id,
                });
                var on = function (name, fn) {
                    stream.addEventListener(name, function (event) { fn(streamPayload(event)); });
                };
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
                // 过程事件 → 日志行（tool/迭代/状态/派单/提及/目标/审批）
                var procText = function (kind, p) {
                    switch (kind) {
                        case 'agent_info': {
                            var who = [p.role_name, p.agent_code].filter(Boolean).join(' · ');
                            var model = p.model_code ? ' · ' + p.model_code : '';
                            return '◆ ' + (who || 'agent') + model;
                        }
                        case 'tool_call': return '⚙ ' + toolBrief(p, false);
                        case 'tool_result': return (p.success === false ? '✗ ' : '✓ ') + toolBrief(p, true);
                        case 'tool_request': {
                            var calls = Array.isArray(p.tool_calls) ? p.tool_calls : [];
                            var names = calls.map(function (c) {
                                return c && (c.name || (c.function && c.function.name) || c.skill_code) || '';
                            }).filter(Boolean);
                            return names.length ? '⚙ 请求工具：' + names.join(', ') : '';
                        }
                        case 'iteration': return '🔁 迭代 ' + (p.iteration || '?') + '/' + (p.max || '?');
                        case 'agent_status': return '· ' + (p.message || p.status || '');
                        case 'team_dispatch': return '⇢ ' + (p.line || 'team dispatch');
                        case 'mention_reply': return '💬 ' + String(p.text || '').slice(0, 160);
                        case 'goal_round': return '🎯 轮次 ' + (p.round || '?') + '/' + (p.max || '?');
                        case 'approval_request': return '⏸ 等待审批：' + (p.skill_code || p.tool_name || 'tool');
                        case 'approval_result': return '✓ 审批：' + (p.decision || 'done');
                    }
                    return '';
                };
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
                on('terminal', function () { finish(); });
                return Promise.resolve(stream.start && stream.start());
            });
        }).catch(function (err) {
            self.logLine('启动失败: ' + (err && err.message ? err.message : err), 'err');
            self.finishRun();
        });
    };

    /* 运行按钮状态：空画布（无流程且无节点）禁用，避免误点后才 alert */
    FlowApp.prototype.updateRunBtn = function () {
        var empty = !this.flowId && this.nodes.length === 0;
        this.$run.disabled = !!(this.running || empty);
        this.$run.title = (empty && !this.running) ? '请先新建或选择一个流程' : '';
    };

    FlowApp.prototype.finishRun = function () {
        this.running = false;
        this.updateRunBtn();
        this.$run.textContent = '▶ 运行流程';
        this.loadRuns();
    };

    /* ================= 画布会话抽屉 ================= */

    var CHAT_API = '/agent/api/v1/chat';
    var CHAT_MODE_LABEL = { build: '生成', assist: '节点助手', task: '角色对话', dispatch: '派单', optimize: '优化提示词' };
    var CHAT_MODE_HINT = {
        build: '描述你想要的流程，助手会直接在画布上创建/调整节点',
        assist: '助手只能修改当前节点及其下游，不能触碰上级节点',
        task: '你在和节点绑定的角色直接对话，可让它执行节点任务',
        dispatch: '输入任务需求，点击发送后作为 AgentTask 派给节点角色执行',
        optimize: '输入优化要求后点击发送；留空发送 = 全面优化，结果回填节点提示词',
    };

    FlowApp.prototype.graphSig = function () {
        try { return JSON.stringify(this.buildGraph()); } catch (e) { return ''; }
    };

    /* 顶栏名称/描述/项目签名：自动保存一并落库（status 属于发布语义，只走手动保存） */
    FlowApp.prototype.metaSig = function () {
        var n = this.$name ? (this.$name.value || '') : '';
        var d = this.$desc ? (this.$desc.value || '') : '';
        var p = this.$project ? (this.$project.value || '0') : '0';
        return n + '|' + d + '|' + p;
    };

    FlowApp.prototype.isDirty = function () {
        var metaDirty = this.metaSig() !== (this.savedMetaSig || '');
        if (!this.flowId) return this.nodes.length > 0 || metaDirty;
        return this.graphSig() !== this.savedSig || metaDirty;
    };

    /* ---------- 画布自动保存 ----------
       节点助手/角色对话/派单/提示词优化等服务端接口按 node_key 查已落库 graph；
       画布任何变更防抖（800ms）或即时落库，保证「新加节点立即成为空节点」。
       immediate=true 用于结构性操作（增删移/拖拽/自动排列），文本输入走防抖。 */
    FlowApp.prototype.queueAutoSave = function (immediate) {
        var self = this;
        if (this._autoSaveTimer) { clearTimeout(this._autoSaveTimer); this._autoSaveTimer = null; }
        if (immediate === true) { this.flushAutoSave(); return; }
        this._autoSaveTimer = setTimeout(function () {
            self._autoSaveTimer = null;
            self.flushAutoSave();
        }, 800);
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
        var p = apiPost(API + '/canvas-sync', {
            flow_id: this.flowId || 0,
            name: this.$name ? (this.$name.value || '').trim() : '',
            description: this.$desc ? (this.$desc.value || '') : '',
            project_id: this.$project ? (parseInt(this.$project.value, 10) || 0) : 0,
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
                return true;
            }
            if (res && res.conflict) {
                // 服务端版本已被助手等推进：本地改动保留为脏，提示刷新而非静默覆盖
                self.showStaleBadge((res.data && res.data.version) || self.flowVersion);
                self.logLine('画布自动保存冲突：服务端已更新，请刷新画布', 'warn');
            } else {
                self.logLine('画布自动保存失败：' + ((res && res.msg) || '未知错误'), 'warn');
            }
            return false;
        }).catch(function () {
            self.logLine('画布自动保存请求失败', 'warn');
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
        apiPost(API + '/canvas-session', {
            flow_id: this.flowId || 0,
            mode: mode,
            node_key: nodeKey || '',
            name: opts.name || '',
            description: opts.description || '',
        }).then(function (res) {
            if (!res || !res.success || !res.data) {
                alert((res && res.msg) || '会话创建失败');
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
            self.chat.nodeKey = d.node_key || '';
            self.chat.flowId = d.flow_id;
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
            self.chat.autoModelCode = d.model_code || '';
            self.chat.modelCode = d.model_code || '';
            self.openChat();
            self.loadChatHistory();
        });
    };

    FlowApp.prototype.openChat = function () {
        if (!this.$chat) return;
        this.$chat.classList.add('open');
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
        if (this.$chatHint) this.$chatHint.textContent = baseHint;
        if (this.$chatInput) this.$chatInput.placeholder =
            this.chat.mode === 'task' ? '给角色助手发消息或布置任务…'
            : this.chat.mode === 'dispatch' ? '输入要派发的任务需求…'
            : this.chat.mode === 'optimize' ? '输入优化要求，留空发送 = 全面优化…'
            : '描述你想要的改动…';
        // 动作模式无会话：隐藏「会话工作台」入口；派单不使用模型选择，隐藏模型栏
        if (this.$chatWorkbench) this.$chatWorkbench.style.display = this.chat.sessionId ? '' : 'none';
        if (this.$chatModelBar) this.$chatModelBar.style.display = this.chat.mode === 'dispatch' ? 'none' : '';
        this.fillChatModelSelect();
        this.startVersionPoll();
        if (this.$chatInput) this.$chatInput.focus();
    };

    FlowApp.prototype.closeChat = function () {
        if (this.$chat) this.$chat.classList.remove('open');
        this.stopVersionPoll();
        this.paintChatBoundNode();
    };

    /** 高亮当前会话绑定的画布节点；无绑定/会话关闭时清除。 */
    FlowApp.prototype.paintChatBoundNode = function () {
        var boundKey = (this.$chat && this.$chat.classList.contains('open'))
            ? (this.chat.nodeKey || '') : '';
        var cards = document.querySelectorAll('.af-nodebox[data-key]');
        for (var i = 0; i < cards.length; i++) {
            var on = boundKey !== '' && cards[i].dataset.key === boundKey;
            cards[i].classList.toggle('is-chatbound', on);
        }
    };

    /** 画布会话模型选择器：首项「自动」=服务端推荐模型，其余为全部文本模型 */
    FlowApp.prototype.fillChatModelSelect = function () {
        var sel = this.$chatModel;
        if (!sel) return;
        var self = this;
        var autoCode = this.chat.autoModelCode || this.chat.modelCode || '';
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
                self.addChatMsg('system', '会话已就绪，发送消息开始。');
                return;
            }
            self.$chatMsgs.innerHTML = '';
            msgs.forEach(function (m) {
                var role = m.role === 'user' ? 'user' : 'assistant';
                self.addChatMsg(role, m.content || '', '');
            });
        });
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
        if (!SR) { btn.style.display = 'none'; return; }
        var self = this;
        this._sr = null;
        btn.addEventListener('click', function () {
            if (self._sr) {
                try { self._sr.stop(); } catch (e) {}
                return;
            }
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
                if (err === 'not-allowed' || err === 'service-not-allowed') {
                    msg = '麦克风权限被拒绝：点击浏览器地址栏左侧的权限图标，允许麦克风后重试';
                } else if (err === 'network') {
                    msg = '语音识别服务不可达：浏览器需联网调用语音识别服务，请检查网络或代理设置后重试';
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
            alert('会话未就绪，请重新打开');
            return;
        }
        this.chat.busy = true;
        if (this.$chatSend) this.$chatSend.disabled = true;
        this.$chatInput.value = '';
        this.addChatMsg('user', text);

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
                self.$chatMsgs.scrollTop = self.$chatMsgs.scrollHeight;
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
            self.$chatMsgs.scrollTop = self.$chatMsgs.scrollHeight;
        };
        var ensureThink = function () {
            if (!thinkEl) {
                thinkEl = el('div', 'af-chat-thinking');
                thinkEl.appendChild(el('div', 'af-think-label', '思考过程'));
                thinkBody = el('div', 'af-think-body', '');
                thinkEl.appendChild(thinkBody);
                ensureProc().appendChild(thinkEl);
            }
            return thinkEl;
        };
        // 发送即给「思考中…」占位，避免长思考期界面静默
        procEl = el('div', 'af-chat-proc');
        pendingLine = el('div', 'af-proc-line pending', '思考中…');
        procEl.appendChild(pendingLine);
        self.$chatMsgs.appendChild(procEl);
        self.$chatMsgs.scrollTop = self.$chatMsgs.scrollHeight;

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
            return apiPromise.then(function (api) {
                var stream = api.createStream(handle.stream_channel, {
                    task_id: handle.task_id,
                    lease_id: handle.lease_id,
                }, {
                    eventTypes: [
                        'attempt_reset', 'chunk', 'thinking', 'agent_info',
                        'tool_call', 'tool_result', 'tool_request',
                        'iteration', 'agent_status',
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
                });
                stream.addEventListener('approval_result', function (event) {
                    addProcLine('info', '✓ 审批已处理');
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
                    }
                    assistantText += chunk;
                    assistantEl.textContent = assistantText;
                    self.$chatMsgs.scrollTop = self.$chatMsgs.scrollHeight;
                });
                stream.addEventListener('completed', function () { finish(); });
                stream.addEventListener('failed', function (event) {
                    var p = streamPayload(event);
                    self.addChatMsg('system', '回合失败：' + ((p && (p.error || p.message)) || ''));
                    finish();
                });
                stream.addEventListener('cancelled', function () { finish(); });
                stream.addEventListener('expired', function () { finish(); });
                stream.addEventListener('terminal', function () { finish(); });
                if (assistantEl === null) {
                    // 无文本输出时兜底气泡（如纯工具回合）
                    var origFinish = finish;
                    finish = function () {
                        if (!assistantEl && toolNotes.length) {
                            assistantEl = self.addChatMsg('assistant', toolNotes.join('\n'), '');
                        } else if (!assistantEl) {
                            self.addChatMsg('assistant', '（无输出）', '');
                        }
                        origFinish();
                    };
                }
                return Promise.resolve(stream.start && stream.start());
            });
        }).catch(function (err) {
            self.addChatMsg('system', '发送失败：' + (err && err.message ? err.message : err));
            self.chat.busy = false;
            if (self.$chatSend) self.$chatSend.disabled = false;
        });
    };

    /* ---------- 画布版本轮询：助手改了画布 → 自动/提示重载 ---------- */

    FlowApp.prototype.startVersionPoll = function () {
        var self = this;
        this.stopVersionPoll();
        this._pollTimer = setInterval(function () { self.checkFlowVersion(false); }, 4000);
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
            new FlowApp(root);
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
