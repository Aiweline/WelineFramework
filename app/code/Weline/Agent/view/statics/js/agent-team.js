/**
 * 团队平台页（Weline_Agent）
 *
 * 参照 OPS /team：组织（角色层级树）/ 项目（统计+明细）/ 任务（审批）/
 * 监控（overview+矩阵+轨迹）/ 流程（列表+跳转编排）。
 * 数据源：/agent/api/v1/team/*（新）+ 复用 task/monitor/flow 既有 API。
 * 渲染层：动态内容一律 textContent/DOM 构建，不经 innerHTML 注入。
 */
(function () {
    'use strict';

    function getConfig() {
        const el = document.getElementById('agent-team-config');
        if (!el) return null;
        try { return JSON.parse(el.textContent); } catch (e) { return null; }
    }

    function apiGet(path) {
        return fetch(path + (path.indexOf('?') >= 0 ? '&' : '?') + '_=' + Date.now(), {
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin',
        }).then(function (r) {
            // 错误码区分：401/403 会话失效、5xx 服务异常、HTML 错误页（SyntaxError）统一翻译
            if (!r.ok) {
                if (r.status === 401 || r.status === 403) {
                    throw new Error('登录已过期或无权限，请刷新页面重新登录');
                }
                if (r.status >= 500) {
                    throw new Error('服务异常（HTTP ' + r.status + '），请稍后重试');
                }
                throw new Error('请求失败（HTTP ' + r.status + '）');
            }
            return r.json().catch(function () {
                throw new Error('服务返回了非 JSON 内容，可能是登录跳转或服务异常');
            });
        });
    }

    // 统一轻提示（BUG-03）：替代原生 alert——非阻塞、正文可复制、自动消隐。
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

    function apiPost(path, body) {
        return fetch(path, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(body || {}),
            credentials: 'same-origin',
        }).then(function (r) { return r.json(); });
    }

    function el(tag, cls, text) {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = String(text);
        return n;
    }

    /* 角色 icon 字段存的是 mdi-* 图标名（后台表单为自由文本），
       前端无图标字体可用——映射成 emoji，未知 mdi 名回退默认人形 */
    const ROLE_ICON_EMOJI = {
        'mdi-robot': '🤖', 'mdi-robot-outline': '🤖', 'mdi-account-tie': '👔',
        'mdi-account': '👤', 'mdi-account-outline': '👤', 'mdi-account-group': '👥',
        'mdi-account-multiple': '👥', 'mdi-graph-outline': '🕸️', 'mdi-chart-line': '📈',
        'mdi-brain': '🧠', 'mdi-lightbulb': '💡', 'mdi-code-tags': '💻',
        'mdi-code-braces': '💻', 'mdi-cog': '⚙️', 'mdi-cog-outline': '⚙️',
        'mdi-star': '⭐', 'mdi-star-outline': '⭐', 'mdi-rocket-launch': '🚀',
        'mdi-pen': '✍️', 'mdi-magnify': '🔍', 'mdi-database': '🗄️',
        'mdi-server': '🖥️', 'mdi-email': '✉️', 'mdi-cellphone': '📱',
        'mdi-shield-account': '🛡️', 'mdi-bullhorn': '📣', 'mdi-cart': '🛒',
    };
    function roleIconGlyph(icon) {
        icon = String(icon || '').trim();
        if (!icon) return '👤';
        if (ROLE_ICON_EMOJI[icon]) return ROLE_ICON_EMOJI[icon];
        if (/^mdi[-_]/i.test(icon)) return '👤';
        return icon; // 已是 emoji 或单字符图标
    }

    function fmtTime(ts) {
        ts = parseInt(ts, 10) || 0;
        if (!ts) return '—';
        const d = new Date(ts * 1000);
        const p = function (n) { return n < 10 ? '0' + n : '' + n; };
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
    }

    /* BUG-24：表格紧凑时间——同年省年份（MM-DD HH:mm 11 字符 vs 16 字符），
       列宽稀缺场景防表格总宽溢出+其他列被挤竖排；跨年仍带全量年份 */
    function fmtTimeShort(ts) {
        ts = parseInt(ts, 10) || 0;
        if (!ts) return '—';
        const d = new Date(ts * 1000);
        const p = function (n) { return n < 10 ? '0' + n : '' + n; };
        const mmdd = p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
        return d.getFullYear() === new Date().getFullYear() ? mmdd : (d.getFullYear() + '-' + mmdd);
    }

    function fmtNum(n) {
        n = parseInt(n, 10) || 0;
        if (n >= 1000000) return (n / 1000000).toFixed(1) + 'M';
        if (n >= 1000) return (n / 1000).toFixed(1) + 'k';
        return '' + n;
    }

    function fmtCost(c) {
        c = parseFloat(c) || 0;
        if (c <= 0) return '0';
        if (c < 0.01) return c.toFixed(4);
        return c.toFixed(2);
    }

    function statusBadge(status) {
        const map = {
            enabled: ['ok', '启用'], disabled: ['warn', '停用'],
            active: ['ok', '启用'], archived: ['warn', '归档'], draft: ['', '草稿'],
            queued: ['info', '排队'], running: ['run', '运行中'],
            awaiting_approval: ['warn', '待审批'], done: ['ok', '完成'],
            failed: ['err', '失败'], cancelled: ['warn', '已取消'],
            review: ['warn', '待审核'], approved: ['ok', '已通过'],
            published: ['ok', '已发布'],
            publishing: ['run', '发布中'], publish_failed: ['err', '发布失败'],
        };
        const m = map[status] || ['', status || '—'];
        return el('span', 'tm-badge ' + m[0], m[1]);
    }

    /* 产物有效状态 = 业务状态 + 发布状态机合成：dispatched/running→发布中、
       published→已发布、failed→发布失败；其余沿用产物自身状态。
       发布状态优先——用户点「派单发布」后要立即在状态上看到进度。 */
    function effectiveDeliverableStatus(d) {
        const ps = String((d && d.publish_state) || 'idle');
        if (ps === 'dispatched' || ps === 'running') return 'publishing';
        if (ps === 'published') return 'published';
        if (ps === 'failed') return 'publish_failed';
        return (d && d.status) || '';
    }

    const TASK_STATUS_TXT = {
        queued: '排队中', running: '运行中', awaiting_approval: '待审批',
        done: '已完成', failed: '失败', cancelled: '已取消',
    };

    /* 执行档位/工作模式 code→中文：badge 不再裸显 ask/plan/code、wm:xxx */
    const TIER_LABELS = { ask: '提问', plan: '规划', code: '执行' };
    function tierLabel(code) {
        return TIER_LABELS[code] || code || '';
    }

    function taskStatusBadge(status) {
        const cls = {
            queued: 'info', running: 'run', awaiting_approval: 'warn',
            done: 'ok', failed: 'err', cancelled: 'warn',
        }[status] || '';
        return el('span', 'tm-badge ' + cls, TASK_STATUS_TXT[status] || status || '—');
    }

    /* ================= 安全 markdown 渲染（REQ-076 产出物预览） =================
       纯 DOM 构建不碰 innerHTML——产出物正文是 LLM/用户内容，按不可信输入处理。
       覆盖：标题/粗斜体/行内码/代码块/列表/表格/链接/引用/分隔线/段落。 */
    function mdInline(text, host) {
        // 行内：**bold** *italic* `code` [text](url) —— 单遍扫描，链接仅放行 http(s)
        const re = /(\*\*([^*]+)\*\*)|(\*([^*]+)\*)|(`([^`]+)`)|(\[([^\]]+)\]\(([^)\s]+)\))/g;
        let last = 0, m;
        while ((m = re.exec(text)) !== null) {
            if (m.index > last) host.appendChild(document.createTextNode(text.slice(last, m.index)));
            if (m[2] !== undefined) {
                host.appendChild(el('strong', '', m[2]));
            } else if (m[4] !== undefined) {
                host.appendChild(el('em', '', m[4]));
            } else if (m[6] !== undefined) {
                host.appendChild(el('code', 'tm-md-code', m[6]));
            } else if (m[8] !== undefined) {
                const href = m[9] || '';
                if (/^https?:\/\//i.test(href)) {
                    const a = el('a', '', m[8]);
                    a.href = href;
                    a.target = '_blank';
                    a.rel = 'noopener';
                    host.appendChild(a);
                } else {
                    host.appendChild(document.createTextNode(m[8]));
                }
            }
            last = re.lastIndex;
        }
        if (last < text.length) host.appendChild(document.createTextNode(text.slice(last)));
    }

    function renderMarkdown(md, container) {
        const lines = String(md || '').split('\n');
        let i = 0, listEl = null, listType = '', para = null;
        function flushPara() { para = null; }
        function closeList() { listEl = null; listType = ''; }
        while (i < lines.length) {
            const line = lines[i];
            const trimmed = line.trim();
            // 代码块 ```
            if (/^```/.test(trimmed)) {
                closeList(); flushPara();
                const buf = [];
                i++;
                while (i < lines.length && !/^```/.test(lines[i].trim())) { buf.push(lines[i]); i++; }
                i++;
                const pre = el('pre', 'tm-md-pre');
                pre.textContent = buf.join('\n');
                container.appendChild(pre);
                continue;
            }
            // 标题
            const h = /^(#{1,6})\s+(.*)$/.exec(trimmed);
            if (h) {
                closeList(); flushPara();
                const lvl = Math.min(4, h[1].length);
                const hh = el('h' + lvl, 'tm-md-h');
                mdInline(h[2], hh);
                container.appendChild(hh);
                i++;
                continue;
            }
            // 分隔线
            if (/^(-{3,}|\*{3,}|_{3,})$/.test(trimmed)) {
                closeList(); flushPara();
                container.appendChild(el('hr', 'tm-md-hr'));
                i++;
                continue;
            }
            // 引用
            if (/^>\s?/.test(trimmed)) {
                closeList(); flushPara();
                const q = el('blockquote', 'tm-md-quote');
                mdInline(trimmed.replace(/^>\s?/, ''), q);
                container.appendChild(q);
                i++;
                continue;
            }
            // 表格（| a | b | 行 + 分隔行）
            if (/^\|.*\|$/.test(trimmed) && i + 1 < lines.length && /^\|[\s:|-]+\|$/.test(lines[i + 1].trim())) {
                closeList(); flushPara();
                const table = el('table', 'tm-md-table');
                const headCells = trimmed.slice(1, -1).split('|').map(function (c) { return c.trim(); });
                const trh = el('tr');
                headCells.forEach(function (c) { const th = el('th'); mdInline(c, th); trh.appendChild(th); });
                table.appendChild(trh);
                i += 2;
                while (i < lines.length && /^\|.*\|$/.test(lines[i].trim())) {
                    const cells = lines[i].trim().slice(1, -1).split('|').map(function (c) { return c.trim(); });
                    const tr = el('tr');
                    cells.forEach(function (c) { const td = el('td'); mdInline(c, td); tr.appendChild(td); });
                    table.appendChild(tr);
                    i++;
                }
                container.appendChild(table);
                continue;
            }
            // 列表
            const ul = /^[-*+]\s+(.*)$/.exec(trimmed);
            const ol = /^\d+[.)]\s+(.*)$/.exec(trimmed);
            if (ul || ol) {
                flushPara();
                const want = ul ? 'ul' : 'ol';
                if (!listEl || listType !== want) {
                    listEl = el(want, 'tm-md-list');
                    container.appendChild(listEl);
                    listType = want;
                }
                const li = el('li');
                mdInline((ul ? ul[1] : ol[1]), li);
                listEl.appendChild(li);
                i++;
                continue;
            }
            // 空行：段落分隔
            if (trimmed === '') {
                closeList(); flushPara();
                i++;
                continue;
            }
            // 普通文本：并入当前段落
            closeList();
            if (!para) {
                para = el('p', 'tm-md-p');
                container.appendChild(para);
                mdInline(trimmed, para);
            } else {
                para.appendChild(document.createTextNode(' '));
                mdInline(trimmed, para);
            }
            i++;
        }
    }

    function TeamApp(root) {
        this.root = root;
        const cfg = getConfig() || {};
        this.cfg = cfg;
        this.apiBase = cfg.apiBase || '/agent/api/v1/team';
        this.taskApi = cfg.taskApi || '/agent/api/v1/task';
        this.monitorApi = cfg.monitorApi || '/agent/api/v1/monitor';
        this.flowApi = cfg.flowApi || '/agent/api/v1/flow';
        this.roleApi = cfg.roleApi || '/agent/api/v1/role';
        this.deliverableApi = cfg.deliverableApi || '/agent/api/v1/deliverable';
        this.materialApi = cfg.materialApi || '/agent/api/v1/material';
        this.i18n = cfg.i18n || {};
        this.roles = [];
        this.roleMap = {};
        this.mgmtRoles = [];
        this.roleMeta = null;
        this.projects = [];
        this.projectMap = {};
        this.rolesLoaded = false;
        this.projectsLoaded = false;
        this.currentView = 'org';
        this._bind();
        // REQ-076 深链：?view=deliverables&dlv=N 直接落产出 tab 并展开 #N 详情
        let startView = 'org';
        try {
            const qs = new URLSearchParams(window.location.search);
            const v = qs.get('view') || qs.get('tab') || '';
            if (v && this.root.querySelector('.tm-tab[data-view="' + v + '"]')) startView = v;
            const dlv = parseInt(qs.get('dlv') || '0', 10);
            if (dlv > 0) this._pendingDlvId = dlv;
            this._pendingDlvSession = parseInt(qs.get('session') || '0', 10) || 0;
            const dsi = this.root.querySelector('#dlvSession');
            if (dsi && this._pendingDlvSession) dsi.value = String(this._pendingDlvSession);
        } catch (e) {}
        if (startView === 'org' && this._hashStartView) startView = this._hashStartView;
        this.showView(startView);
    }

    TeamApp.prototype.t = function (key, fallback) {
        return this.i18n[key] || fallback || key;
    };

    TeamApp.prototype._bind = function () {
        const self = this;
        const tabs = this.root.querySelector('#tmTabs');
        if (tabs) {
            tabs.querySelectorAll('.tm-tab').forEach(function (tab) {
                tab.addEventListener('click', function () {
                    self.showView(tab.getAttribute('data-view'));
                });
            });
        }
        // 左侧栏「团队平台」菜单：与视图切换同源
        const platNav = this.root.querySelector('#tmPlatformNav');
        if (platNav) {
            platNav.querySelectorAll('.tm-plat-link').forEach(function (link) {
                link.addEventListener('click', function (e) {
                    e.preventDefault();
                    self.showView(link.getAttribute('data-view'));
                });
            });
        }
        // hash 深链：#deliverables 直达对应视图
        try {
            const hv = (window.location.hash || '').replace(/^#/, '');
            if (hv && this.root.querySelector('.tm-plat-link[data-view="' + hv + '"]')) {
                this._hashStartView = hv;
            }
        } catch (e) {}
        window.addEventListener('hashchange', function () {
            const v = (window.location.hash || '').replace(/^#/, '');
            if (v && self.root.querySelector('.tm-plat-link[data-view="' + v + '"]') && v !== self.currentView) {
                self.showView(v);
            }
        });
        const refresh = this.root.querySelector('#tmRefresh');
        if (refresh) refresh.addEventListener('click', function () { self.refresh(); });
        // 组织视图：顶级角色新增入口（无上级，project=0）
        const addRootRole = this.root.querySelector('#tmAddRootRole');
        if (addRootRole) addRootRole.addEventListener('click', function () { self.openRoleEditor({ parent_role_id: 0, project_id: 0 }); });
        // 新建团队组织（项目）：组织视图与项目视图两个入口
        const addOrg = this.root.querySelector('#tmAddOrgBtn');
        if (addOrg) addOrg.addEventListener('click', function () { self.openProjectEditor(); });
        const projNew = this.root.querySelector('#projNewBtn');
        if (projNew) projNew.addEventListener('click', function () { self.openProjectEditor(); });

        // 刷新按钮防抖：1s 内重复点击忽略（加载本身有请求合流，但避免 msg 闪烁）
        const reloadGuard = function (fn) {
            let last = 0;
            return function () {
                const now = Date.now();
                if (now - last < 1000) return;
                last = now;
                fn();
            };
        };
        // 过滤条件变化 → 回到第 1 页
        const resetTaskPage = function () { self._taskPage = 1; self.loadTasks(); };
        const taskReload = this.root.querySelector('#taskReload');
        if (taskReload) taskReload.addEventListener('click', reloadGuard(resetTaskPage));
        const taskProject = this.root.querySelector('#taskProject');
        if (taskProject) taskProject.addEventListener('change', resetTaskPage);
        const taskStatus = this.root.querySelector('#taskStatus');
        if (taskStatus) taskStatus.addEventListener('change', resetTaskPage);
        const taskQ = this.root.querySelector('#taskQ');
        if (taskQ) {
            let taskQTimer = null;
            taskQ.addEventListener('input', function () {
                clearTimeout(taskQTimer);
                taskQTimer = setTimeout(resetTaskPage, 350);
            });
        }
        // 批量审批：表头全选 + 批量按钮
        const taskCheckAll = this.root.querySelector('#taskCheckAll');
        if (taskCheckAll) {
            taskCheckAll.addEventListener('change', function () {
                self._taskChecked = self._taskChecked || {};
                self.root.querySelectorAll('.tm-task-check').forEach(function (b) {
                    b.checked = taskCheckAll.checked;
                    self._taskChecked[b.dataset.taskId] = taskCheckAll.checked;
                });
                self.paintTaskBatchBar();
            });
        }
        const taskBatchApprove = this.root.querySelector('#taskBatchApprove');
        if (taskBatchApprove) taskBatchApprove.addEventListener('click', function () { self.batchTaskAction('approve'); });
        const taskBatchReject = this.root.querySelector('#taskBatchReject');
        if (taskBatchReject) taskBatchReject.addEventListener('click', function () { self.batchTaskAction('reject'); });

        const monReload = this.root.querySelector('#monReload');
        if (monReload) monReload.addEventListener('click', reloadGuard(function () { self.loadMonitor(); }));
        const monDays = this.root.querySelector('#monDays');
        if (monDays) monDays.addEventListener('change', function () { self.loadMonitor(); });

        const roleProjectFilter = this.root.querySelector('#roleProjectFilter');
        if (roleProjectFilter) roleProjectFilter.addEventListener('change', function () { self.renderRoles(); });
        const roleNewBtn = this.root.querySelector('#roleNewBtn');
        if (roleNewBtn) roleNewBtn.addEventListener('click', function () { self.openRoleEditor(null); });

        const dlvReload = this.root.querySelector('#dlvReload');
        if (dlvReload) dlvReload.addEventListener('click', reloadGuard(function () { self.loadDeliverables(); }));
        const dlvProject = this.root.querySelector('#dlvProject');
        if (dlvProject) dlvProject.addEventListener('change', function () { self.loadDeliverables(); });
        const dlvStatus = this.root.querySelector('#dlvStatus');
        if (dlvStatus) dlvStatus.addEventListener('change', function () { self.loadDeliverables(); });
        const dlvQ = this.root.querySelector('#dlvQ');
        if (dlvQ) {
            let dlvQTimer = null;
            dlvQ.addEventListener('input', function () {
                clearTimeout(dlvQTimer);
                dlvQTimer = setTimeout(function () { self.loadDeliverables(); }, 350);
            });
        }

        const dlvSession = this.root.querySelector('#dlvSession');
        if (dlvSession) {
            if (this._pendingDlvSession) dlvSession.value = String(this._pendingDlvSession);
            let dlvSTimer = null;
            dlvSession.addEventListener('input', function () {
                clearTimeout(dlvSTimer);
                dlvSTimer = setTimeout(function () { self.loadDeliverables(); }, 350);
            });
        }

        const matReload = this.root.querySelector('#matReload');
        if (matReload) matReload.addEventListener('click', function () { self.loadMaterials(); });
        const matNewBtn = this.root.querySelector('#matNewBtn');
        if (matNewBtn) matNewBtn.addEventListener('click', function () { self.openMaterialEditor(null); });
        ['matProject', 'matScope'].forEach(function (id) {
            const n = self.root.querySelector('#' + id);
            if (n) n.addEventListener('change', function () { self.loadMaterials(); });
        });
        const matQ = this.root.querySelector('#matQ');
        if (matQ) {
            let matQTimer = null;
            matQ.addEventListener('input', function () {
                clearTimeout(matQTimer);
                matQTimer = setTimeout(function () { self.loadMaterials(); }, 350);
            });
        }
    };

    /* 工作模式 code→中文名（roleMeta.work_modes），badge/标签统一走这里 */
    TeamApp.prototype.modeLabelOf = function (code) {
        if (!code) return '';
        const modes = (this.roleMeta && this.roleMeta.work_modes) || [];
        const hit = modes.find(function (m) { return m.code === code; });
        return hit ? (hit.name || code) : code;
    };

    TeamApp.prototype.showView = function (name) {
        this.currentView = name;
        this.root.querySelectorAll('.tm-tab').forEach(function (tab) {
            tab.classList.toggle('active', tab.getAttribute('data-view') === name);
        });
        // 左侧栏菜单 active 同步 + hash 深链
        this.root.querySelectorAll('.tm-plat-link').forEach(function (link) {
            link.classList.toggle('active', link.getAttribute('data-view') === name);
        });
        try {
            if ((window.location.hash || '') !== '#' + name) {
                history.replaceState(null, '', '#' + name);
            }
        } catch (e) {}
        this.root.querySelectorAll('.tm-view').forEach(function (v) {
            v.classList.toggle('active', v.id === 'tmView' + name.charAt(0).toUpperCase() + name.slice(1));
        });
        if (name === 'org') this.loadOrg();
        else if (name === 'roles') this.loadRoles();
        else if (name === 'projects') this.loadProjects();
        else if (name === 'materials') this.loadMaterials();
        else if (name === 'tasks') this.loadTasks();
        else if (name === 'monitor') { this.loadMonitor(); this.startMonitorPoll(); }
        else if (name === 'flows') this.loadFlows();
        else if (name === 'deliverables') this.loadDeliverables();
        if (name !== 'monitor') this.stopMonitorPoll();
    };

    /* 监控视图自动刷新：20s 轮询，让运行中/待审批数字保持活数据 */
    TeamApp.prototype.startMonitorPoll = function () {
        this.stopMonitorPoll();
        var self = this;
        this._monPollTimer = setInterval(function () {
            if (self.currentView !== 'monitor') { self.stopMonitorPoll(); return; }
            self.loadMonitor(true);
        }, 20000);
    };

    TeamApp.prototype.stopMonitorPoll = function () {
        if (this._monPollTimer) {
            clearInterval(this._monPollTimer);
            this._monPollTimer = null;
        }
    };

    TeamApp.prototype.refresh = function () {
        if (this.currentView === 'org') { this.rolesLoaded = false; this.loadOrg(); }
        else if (this.currentView === 'roles') this.loadRoles(true);
        else if (this.currentView === 'projects') { this.projectsLoaded = false; this.loadProjects(); }
        else if (this.currentView === 'materials') this.loadMaterials();
        else if (this.currentView === 'tasks') this.loadTasks();
        else if (this.currentView === 'monitor') this.loadMonitor();
        else if (this.currentView === 'flows') this.loadFlows();
        else if (this.currentView === 'deliverables') this.loadDeliverables();
    };

    /* ================= 数据：角色 / 项目 ================= */

    TeamApp.prototype.ensureRoles = function () {
        const self = this;
        if (this.rolesLoaded) return Promise.resolve(this.roles);
        return apiGet(this.apiBase + '/org').then(function (res) {
            if (!res || !res.success) throw new Error((res && res.msg) || 'org failed');
            self.roles = res.data.roles || [];
            self.roleMap = {};
            self.roles.forEach(function (r) { self.roleMap[r.role_id] = r; });
            self.rolesLoaded = true;
            return self.roles;
        });
    };

    /**
     * 新建团队组织（项目）：名称 + 工作目录 + 状态 → POST /agent/api/v1/project/save。
     * 项目即组织树里的分组（project_id），创建后刷新项目缓存与当前视图。
     */
    TeamApp.prototype.openProjectEditor = function () {
        const self = this;
        const old = document.getElementById('tmProjectModal');
        if (old) old.remove();
        const overlay = el('div', 'tm-modal-overlay');
        overlay.id = 'tmProjectModal';
        const box = el('div', 'tm-modal');
        box.appendChild(el('div', 'tm-modal-title', '新建团队组织（项目）'));
        const grid = el('div', 'tm-form-grid');
        const mkField = function (label, input, hint) {
            const f = el('label', 'tm-field');
            f.appendChild(el('span', 'tm-field-label', label));
            f.appendChild(input);
            if (hint) f.appendChild(el('span', 'tm-field-hint', hint));
            grid.appendChild(f);
            return input;
        };
        const name = document.createElement('input');
        name.className = 'tm-input';
        name.placeholder = '如：长安汉服运营组';
        const workdir = document.createElement('input');
        workdir.className = 'tm-input';
        workdir.placeholder = '可选：项目工作目录绝对路径';
        const status = document.createElement('select');
        status.className = 'tm-input';
        [['active', '启用'], ['paused', '暂停'], ['disabled', '停用']].forEach(function (o) {
            const opt = document.createElement('option');
            opt.value = o[0];
            opt.textContent = o[1];
            status.appendChild(opt);
        });
        mkField('名称', name, '组织/团队显示名，必填');
        mkField('工作目录', workdir, '留空则用默认工作区');
        mkField('状态', status);
        box.appendChild(grid);
        const msg = el('div', 'tm-msg');
        box.appendChild(msg);
        const ops = el('div', 'tm-modal-ops');
        const cancel = el('button', 'tm-btn', '取消');
        cancel.type = 'button';
        cancel.addEventListener('click', function () { overlay.remove(); });
        const create = el('button', 'tm-btn primary', '创建');
        create.type = 'button';
        create.addEventListener('click', function () {
            const payload = { name: name.value.trim(), workdir: workdir.value.trim(), status: status.value };
            if (!payload.name) { msg.textContent = '名称不能为空'; name.focus(); return; }
            create.disabled = true;
            msg.textContent = '创建中…';
            apiPost('/agent/api/v1/project/save', payload).then(function (res) {
                if (!res || !res.success) {
                    msg.textContent = (res && res.msg) || '创建失败';
                    create.disabled = false;
                    return;
                }
                overlay.remove();
                notify('✓ 组织已创建：' + payload.name);
                self.projectsLoaded = false;
                if (self.currentView === 'org') {
                    self.loadOrg();
                } else {
                    self.loadProjects();
                }
            }).catch(function (e) {
                msg.textContent = '创建失败：' + (e && e.message ? e.message : e);
                create.disabled = false;
            });
        });
        ops.appendChild(cancel);
        ops.appendChild(create);
        box.appendChild(ops);
        overlay.appendChild(box);
        overlay.addEventListener('click', function (e) { if (e.target === overlay) overlay.remove(); });
        document.body.appendChild(overlay);
        name.focus();
    };

    TeamApp.prototype.ensureProjects = function () {
        const self = this;
        if (this.projectsLoaded) return Promise.resolve(this.projects);
        return apiGet(this.apiBase + '/projects').then(function (res) {
            if (!res || !res.success) throw new Error((res && res.msg) || 'projects failed');
            self.projects = res.data.projects || [];
            self.projectMap = {};
            self.projects.forEach(function (p) { self.projectMap[p.project_id] = p; });
            self.projectsLoaded = true;
            return self.projects;
        });
    };

    TeamApp.prototype.projectName = function (pid) {
        const p = this.projectMap[pid];
        return p ? (p.name || p.project_key || ('#' + pid)) : ('#' + pid);
    };

    TeamApp.prototype.roleName = function (rid) {
        const r = this.roleMap[rid];
        // BUG-369：已删除角色的 usage/任务化石行裸 #id 示众——补 tombstone 文案，
        // 用户能区分「活跃角色」与「历史遗迹」，不再误以为平台渲染故障
        return r ? (r.name || r.code || ('#' + rid)) : (rid ? ('已删除角色 #' + rid) : '—');
    };

    /* ================= 组织 ================= */

    TeamApp.prototype.loadOrg = function () {
        const self = this;
        const box = this.root.querySelector('#orgTree');
        const msg = this.root.querySelector('#orgMsg');
        msg.textContent = this.t('loading', '加载中…');
        // 工作模式徽标需要 roleMeta.work_modes 中文名，与角色列表并行预取；
        // ensureProjects 供分组头解析项目名（2026-12-04 系统/项目组织并列分组）
        Promise.all([this.ensureRoles(), this.ensureRoleMeta(), this.ensureProjects().catch(function () { return []; })]).then(function (results) {
            const roles = results[0];
            msg.textContent = '';
            box.innerHTML = '';
            if (!roles.length) {
                box.appendChild(el('div', 'tm-empty', self.t('noData', '暂无数据')));
                return;
            }
            // 按 parent_role_id 建树；parent 缺失/自环的节点提升为根
            const byId = {};
            roles.forEach(function (r) { byId[r.role_id] = r; });

            // 分组（2026-12-23 用户裁决）：project_id>0 归项目；全局角色再分两类——
            //   g:system = 控制平面（总控/OPC 老板/总监/主管/流程生成助手）
            //   g:global = 通用助手（默认全局角色、R_ 运营角色、无系统标记的辅助角色）
            // 分组只影响展示：parent 跨组时在组内提升为根，不改库数据。
            const isGlobalHelper = function (r) {
                if (String(r.code) === 'general') return true;
                if (parseInt(r.is_system, 10) !== 1) return true;
                return parseInt(r.is_default, 10) === 1 && !(parseInt(r.parent_role_id, 10) || 0);
            };
            const groupKeyOf = function (r) {
                const pid = parseInt(r.project_id, 10) || 0;
                if (pid > 0) return 'p:' + pid;
                return isGlobalHelper(r) ? 'g:global' : 'g:system';
            };
            const groupLabel = function (key) {
                if (key === 'g:system') return self.t('systemOrg', '系统') + ' · 控制平面';
                if (key === 'g:global') return self.t('globalOrg', '全局') + ' · 通用助手';
                return self.projectLabel(parseInt(key.replace('p:', ''), 10) || 0);
            };
            const groupOrder = [];
            const groupMap = {};
            roles.forEach(function (r) {
                const key = groupKeyOf(r);
                if (!groupMap[key]) { groupMap[key] = []; groupOrder.push(key); }
                groupMap[key].push(r);
            });
            groupOrder.sort(function (a, b) {
                const rank = function (k) { return k === 'g:system' ? 0 : k === 'g:global' ? 1 : 2; };
                if (rank(a) !== rank(b)) return rank(a) - rank(b);
                return (parseInt(a.replace('p:', ''), 10) || 0) - (parseInt(b.replace('p:', ''), 10) || 0);
            });

            // seen = 已渲染集合：入口即标记，防环并保证每个节点只渲染一次
            const seen = {};
            const renderGroup = function (key) {
                const wrap = el('div', 'tm-card tm-org-group');
                wrap.dataset.group = key;
                let collapsed = false;
                try { collapsed = localStorage.getItem('tm.org.group.' + key) === '1'; } catch (e) {}
                if (collapsed) wrap.classList.add('collapsed');
                const head = el('div', 'tm-card-h tm-org-group-head');
                const caret = el('span', 'tm-org-group-caret', collapsed ? '▸' : '▾');
                head.appendChild(caret);
                head.appendChild(el('span', '', groupLabel(key)));
                head.appendChild(el('span', 'tm-badge info', String((groupMap[key] || []).length)));
                const addBtn = el('button', 'tm-org-group-add', '＋');
                addBtn.type = 'button';
                addBtn.title = '在该分组新增顶级角色';
                addBtn.addEventListener('click', function (e) {
                    e.stopPropagation();
                    const pid = key.indexOf('p:') === 0 ? (parseInt(key.slice(2), 10) || 0) : 0;
                    self.openRoleEditor({ parent_role_id: 0, project_id: pid });
                });
                head.appendChild(addBtn);
                head.title = '点击收起 / 展开分组';
                head.setAttribute('role', 'button');
                head.tabIndex = 0;
                const toggleGroup = function () {
                    const on = wrap.classList.toggle('collapsed');
                    caret.textContent = on ? '▸' : '▾';
                    try { localStorage.setItem('tm.org.group.' + key, on ? '1' : '0'); } catch (e) {}
                };
                head.addEventListener('click', toggleGroup);
                head.addEventListener('keydown', function (e) {
                    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggleGroup(); }
                });
                wrap.appendChild(head);
                const body = el('div', 'tm-card-b');
                body.style.padding = '0';
                wrap.appendChild(body);
                box.appendChild(wrap);
                return body;
            };
            groupOrder.forEach(function (key) {
                const list = groupMap[key] || [];
                const inGroup = {};
                list.forEach(function (r) { inGroup[r.role_id] = true; });
                const childrenOf = {};
                const roots = [];
                list.forEach(function (r) {
                    const pid = parseInt(r.parent_role_id, 10) || 0;
                    if (pid > 0 && inGroup[pid] && pid !== r.role_id && byId[pid]) {
                        (childrenOf[pid] = childrenOf[pid] || []).push(r);
                    } else {
                        roots.push(r);
                    }
                });
                roots.sort(function (a, b) { return (parseInt(b.is_default, 10) - parseInt(a.is_default, 10)) || (a.role_id - b.role_id); });
                const body = renderGroup(key);
                roots.forEach(function (r) {
                    if (!seen[r.role_id]) body.appendChild(self.orgNode(r, childrenOf, byId, seen, 0));
                });
                // 兜底：组内纯环/孤儿节点不在任何根的子树里，补渲染进本组，避免整批消失
                list.forEach(function (r) {
                    if (seen[r.role_id]) return;
                    body.appendChild(self.orgNode(r, childrenOf, byId, seen, 0));
                });
            });
        }).catch(function (e) {
            msg.textContent = '';
            const d = el('div', 'tm-msg err', self.t('loadFailed', '加载失败：') + (e && e.message ? e.message : e));
            msg.parentNode.insertBefore(d, msg.nextSibling);
        });
    };

    TeamApp.prototype.orgNode = function (role, childrenOf, byId, seen, depth) {
        const self = this;
        seen[role.role_id] = true;
        const kids = (childrenOf[role.role_id] || []).filter(function (c) {
            return !seen[c.role_id];
        });
        const node = el('div', 'tm-org-node');
        const row = el('div', 'tm-org-row');
        if (kids.length) {
            const caret = el('span', 'tm-org-caret', '▾');
            caret.title = '收起 / 展开下属';
            caret.setAttribute('role', 'button');
            caret.tabIndex = 0;
            const toggleNode = function () {
                const on = node.classList.toggle('org-collapsed');
                caret.textContent = on ? '▸' : '▾';
            };
            caret.addEventListener('click', function (e) {
                e.stopPropagation();
                toggleNode();
            });
            caret.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.stopPropagation(); toggleNode(); }
            });
            row.appendChild(caret);
        }
        row.appendChild(el('div', 'tm-org-ico', roleIconGlyph(role.icon)));
        const main = el('div', 'tm-org-main');
        const nameLine = el('div', 'tm-org-name');
        // BUG-304：名称+code 与徽章组各收进独立单元——宽屏同行视觉不变；
        // 窄屏徽章作为整组换行（而非按 DOM 序逐个溢出散乱孤行），行结构统一。
        const titleWrap = el('span', 'tm-org-title');
        titleWrap.appendChild(el('span', 'tm-org-nametext', role.name || role.code || ('#' + role.role_id)));
        titleWrap.appendChild(el('span', 'tm-org-code', role.code || ''));
        nameLine.appendChild(titleWrap);
        const badgeWrap = el('span', 'tm-org-badges');
        if (parseInt(role.is_system, 10) === 1) {
            const sysB = el('span', 'tm-badge info', '系统');
            sysB.title = '系统角色：平台控制平面固定件，不允许修改';
            badgeWrap.appendChild(sysB);
        }
        if (parseInt(role.is_default, 10) === 1) badgeWrap.appendChild(el('span', 'tm-badge info', '默认'));
        const stB = statusBadge(role.status === 'enabled' ? 'enabled' : 'disabled');
        badgeWrap.appendChild(stB);
        if (role.exec_tier) {
            const tB = el('span', 'tm-badge', tierLabel(role.exec_tier));
            tB.title = '执行档位（提问/规划/执行）';
            badgeWrap.appendChild(tB);
        }
        if (role.work_mode) {
            const wB = el('span', 'tm-badge', self.modeLabelOf(role.work_mode));
            wB.title = '工作模式（方法论）';
            badgeWrap.appendChild(wB);
        }
        nameLine.appendChild(badgeWrap);
        main.appendChild(nameLine);
        if (role.description) {
            const d = el('div', 'tm-org-desc', role.description);
            d.title = role.description;
            main.appendChild(d);
        }
        row.appendChild(main);
        // BUG-127（2026-11-30）：org 树行尾补紧凑操作组（复用 roles tab 四件套）——
        // 原纯只读浏览面，用户想操作组织树里的角色必须意识到「角色管理」tab 才有按钮，
        // 可发现性断点。stopPropagation 防误触行点击展开明细。
        const orgOps = el('span', 'tm-role-ops');
        const mkOrgBtn = function (label, fn, cls) {
            const b = el('button', 'tm-btn sm' + (cls ? ' ' + cls : ''), label);
            b.type = 'button';
            b.addEventListener('click', function (e) { e.stopPropagation(); fn(); });
            return b;
        };
        // 系统角色锁定（2026-12-04 用户立法）：平台控制平面固定件只留「＋下属」，
        // 编辑/停用/删除全部隐藏（服务端同步拒写，双保险）。
        const isSys = parseInt(role.is_system, 10) === 1;
        orgOps.appendChild(mkOrgBtn('＋下属', function () {
            self.openRoleEditor({ parent_role_id: role.role_id, project_id: role.project_id || 0 });
        }));
        if (!isSys) {
            orgOps.appendChild(mkOrgBtn('编辑', function () { self.openRoleEditor(role); }));
            orgOps.appendChild(mkOrgBtn(role.status === 'enabled' ? '停用' : '启用', function () { self.toggleRole(role); }));
            orgOps.appendChild(mkOrgBtn('删除', function () { self.deleteRole(role); }, 'danger'));
        }
        row.appendChild(orgOps);
        node.appendChild(row);

        // 明细（点击展开）
        const detail = el('div', 'tm-org-detail');
        const kv = el('div', 'tm-kv');
        const addKv = function (k, v) {
            kv.appendChild(el('div', 'tm-k', k));
            kv.appendChild(el('div', '', v === undefined || v === null || v === '' ? '—' : String(v)));
        };
        addKv('role_id', role.role_id);
        addKv('agent_code', role.agent_code);
        addKv('上级角色', role.parent_role_id ? self.roleName(role.parent_role_id) : '（根）');
        addKv('更新时间', fmtTime(role.updated_at));
        detail.appendChild(kv);
        node.appendChild(detail);
        row.addEventListener('click', function () {
            detail.classList.toggle('open');
        });

        // 子节点（kids 已在入口计算；seen 防重）
        if (kids.length) {
            const wrap = el('div', 'tm-org-children');
            kids.sort(function (a, b) { return a.role_id - b.role_id; });
            kids.forEach(function (c) {
                wrap.appendChild(self.orgNode(c, childrenOf, byId, seen, depth + 1));
            });
            node.appendChild(wrap);
        }
        return node;
    };

    /* ================= 项目 ================= */

    TeamApp.prototype.loadProjects = function () {
        const self = this;
        const box = this.root.querySelector('#projList');
        const detail = this.root.querySelector('#projDetail');
        const msg = this.root.querySelector('#projMsg');
        detail.hidden = true;
        msg.textContent = this.t('loading', '加载中…');
        // 项目明细的工作模式徽标需要 roleMeta.work_modes 中文名
        Promise.all([this.ensureProjects(), this.ensureRoleMeta()]).then(function (results) {
            const projects = results[0];
            msg.textContent = '';
            box.innerHTML = '';
            if (!projects.length) {
                box.appendChild(el('div', 'tm-empty', self.t('noData', '暂无数据')));
                return;
            }
            const card = el('div', 'tm-card');
            const body = el('div', 'tm-card-b');
            body.style.padding = '0';
            const table = el('table', 'tm-table');
            const thead = el('thead');
            const hr = el('tr');
            ['ID', '项目', '状态', '会话', '任务', '待审批', '流程', '最近活跃', '工作目录', '沙盒'].forEach(function (h) {
                hr.appendChild(el('th', '', h));
            });
            thead.appendChild(hr);
            table.appendChild(thead);
            const tbody = el('tbody');
            projects.forEach(function (p) {
                const tr = el('tr', 'clickable');
                tr.appendChild(el('td', 'tm-mono', p.project_id));
                const nameTd = el('td');
                nameTd.appendChild(el('div', '', p.name || p.project_key || ('#' + p.project_id)));
                nameTd.appendChild(el('div', 'tm-mono', p.project_key || ''));
                tr.appendChild(nameTd);
                const stTd = el('td');
                stTd.appendChild(statusBadge(p.status));
                tr.appendChild(stTd);
                tr.appendChild(el('td', '', fmtNum(p.sessions_count)));
                tr.appendChild(el('td', '', fmtNum(p.tasks_total)));
                tr.appendChild(el('td', '', p.tasks_awaiting_approval > 0 ? String(p.tasks_awaiting_approval) : '—'));
                tr.appendChild(el('td', '', fmtNum(p.flows_count)));
                tr.appendChild(el('td', 'tm-mono tm-nowrap', fmtTimeShort(p.last_activity)));
                tr.appendChild(el('td', 'tm-mono', p.workdir ? p.workdir : '—'));
                tr.appendChild(el('td', '', p.sandbox ? '开' : '关'));
                tr.addEventListener('click', function () { self.loadProjectDetail(p.project_id); });
                tbody.appendChild(tr);
            });
            table.appendChild(tbody);
            body.appendChild(table);
            card.appendChild(body);
            box.appendChild(card);
        }).catch(function (e) {
            msg.textContent = self.t('loadFailed', '加载失败：') + (e && e.message ? e.message : e);
            msg.className = 'tm-msg err';
        });
    };

    TeamApp.prototype.loadProjectDetail = function (pid) {
        const self = this;
        const box = this.root.querySelector('#projDetail');
        const msg = this.root.querySelector('#projMsg');
        box.hidden = false;
        box.innerHTML = '';
        msg.textContent = this.t('loading', '加载中…');
        // 工作模式徽标需要 roleMeta（loadProjects 已预取，多数情况 no-op）
        this.ensureRoleMeta();
        // BUG-138（2026-11-30 R61）：roleMap 只由组织 tab 的 ensureRoles 填充——
        // 深链直进项目 tab（#projects）时 roleMap 空，明细里角色全部退化为 #id 裸数字。
        // 角色名解析是渲染前置依赖：detail 与 roles 并行请求、双就绪后才渲染，
        // roles 失败不阻塞明细（退化 #id 既有行为兜底）。
        Promise.all([
            apiGet(this.apiBase + '/project?id=' + encodeURIComponent(pid)),
            this.ensureRoles().catch(function () { return null; })
        ]).then(function (results) {
            const res = results[0];
            msg.textContent = '';
            if (!res || !res.success) {
                msg.textContent = self.t('loadFailed', '加载失败：') + ((res && res.msg) || '');
                msg.className = 'tm-msg err';
                return;
            }
            const d = res.data || {};
            const p = d.project || {};
            self.renderProjectDetail(box, p, d.sessions || [], d.tasks || [], d.flows || []);
            box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }).catch(function (e) {
            msg.textContent = self.t('loadFailed', '加载失败：') + (e && e.message ? e.message : e);
            msg.className = 'tm-msg err';
        });
    };

    TeamApp.prototype.renderProjectDetail = function (box, p, sessions, tasks, flows) {
        const self = this;
        box.innerHTML = '';
        const card = el('div', 'tm-card');
        const head = el('div', 'tm-card-h');
        head.appendChild(el('span', '', self.t('projectDetail', '项目明细') + '：' + (p.name || ('#' + p.project_id))));
        head.appendChild(statusBadge(p.status));
        if (p.sandbox) head.appendChild(el('span', 'tm-badge info', '沙盒开'));
        if (p.work_mode_code) head.appendChild(el('span', 'tm-badge', self.modeLabelOf(p.work_mode_code)));
        const spacer = el('span', '');
        spacer.style.flex = '1';
        head.appendChild(spacer);
        const chatBtn = el('a', 'tm-btn sm', self.t('backToChat', '去对话'));
        chatBtn.href = (self.cfg.chatUrl || '/agent/frontend/chat');
        head.appendChild(chatBtn);
        card.appendChild(head);

        const body = el('div', 'tm-card-b');
        const meta = el('div', 'tm-mono');
        // BUG-137（2026-11-30 R61）：裸英文键歼灭——key:/owner:/workdir:/created: 直渲歼灭为 i18n 标签；
        // owner_type 裸 token（user#1）同族歼灭为类型中文映射。
        const OWNER_TYPE_TXT = {
            user: self.t('cbUser', '用户'),
            role: self.t('sessRole', '角色'),
            system: self.t('cbSystem', '系统'),
            agent: self.t('cbAgent', '智能体')
        };
        const ownerTypeTxt = OWNER_TYPE_TXT[p.owner_type] || p.owner_type || '—';
        meta.textContent = self.t('projKey', '标识') + ':' + (p.project_key || '—')
            + ' · ' + self.t('projOwner', '归属') + ':' + ownerTypeTxt + '#' + (p.owner_id || 0)
            + ' · ' + self.t('projWorkdir', '工作目录') + ':' + (p.workdir || '—')
            + ' · ' + self.t('projCreated', '创建') + ':' + fmtTime(p.created_time);
        body.appendChild(meta);

        // 会话
        body.appendChild(el('div', 'tm-org-desc', self.t('sessions', '会话') + '（' + sessions.length + '）'));
        if (!sessions.length) {
            body.appendChild(el('div', 'tm-empty', self.t('noData', '暂无数据')));
        } else {
            sessions.forEach(function (s) {
                const row = el('div', 'tm-org-row');
                row.style.cursor = 'default';
                const main = el('div', 'tm-org-main');
                main.appendChild(el('div', 'tm-org-name', s.title || ('#' + s.session_id)));
                main.appendChild(el('div', 'tm-org-desc',
                    self.t('sessRole', '角色') + ':' + self.roleName(s.role_id)
                    + ' · ' + self.t('sessMsgs', '消息') + ':' + s.message_count
                    + ' · ' + self.t('sessTok', '令牌') + ':' + fmtNum(s.total_tokens)));
                row.appendChild(main);
                row.appendChild(el('span', 'tm-mono', fmtTime(s.updated_at)));
                body.appendChild(row);
            });
        }

        // 任务
        body.appendChild(el('div', 'tm-org-desc', self.t('tasks', '任务') + '（' + tasks.length + '）'));
        if (!tasks.length) {
            body.appendChild(el('div', 'tm-empty', self.t('noData', '暂无数据')));
        } else {
            tasks.slice(0, 20).forEach(function (tk) {
                const row = el('div', 'tm-org-row');
                row.style.cursor = 'default';
                const main = el('div', 'tm-org-main');
                main.appendChild(el('div', 'tm-org-name', '#' + tk.task_id + ' · ' + (tk.prompt || '').slice(0, 60)));
                main.appendChild(el('div', 'tm-org-desc',
                    '→ ' + self.roleName(tk.assignee_role_id) + (tk.assignee_agent_code ? ' / 实例·' + tk.assignee_agent_code : '')
                    + ' · ' + fmtTimeShort(tk.created_time)));
                row.appendChild(main);
                row.appendChild(taskStatusBadge(tk.status));
                body.appendChild(row);
            });
        }

        // 流程
        body.appendChild(el('div', 'tm-org-desc', self.t('flows', '流程') + '（' + flows.length + '）'));
        if (!flows.length) {
            body.appendChild(el('div', 'tm-empty', self.t('noData', '暂无数据')));
        } else {
            flows.forEach(function (f) {
                const row = el('div', 'tm-org-row');
                row.style.cursor = 'default';
                const main = el('div', 'tm-org-main');
                main.appendChild(el('div', 'tm-org-name', f.name || ('#' + f.flow_id)));
                main.appendChild(el('div', 'tm-org-desc', 'v' + f.version + ' · ' + fmtTime(f.updated_time)));
                row.appendChild(main);
                row.appendChild(statusBadge(f.status));
                body.appendChild(row);
            });
        }

        card.appendChild(body);
        box.appendChild(card);
    };

    /* ================= 任务 ================= */

    TeamApp.prototype.loadTasks = function () {
        const self = this;
        const tbody = this.root.querySelector('#taskRows');
        const msg = this.root.querySelector('#taskMsg');
        const projectSel = this.root.querySelector('#taskProject');
        const statusSel = this.root.querySelector('#taskStatus');
        // 刷新防闪烁：有旧数据时不清空 tbody，只在拿到新数据后替换
        const hadRows = tbody.children.length > 0;
        if (!hadRows) {
            msg.textContent = this.t('loading', '加载中…');
            tbody.innerHTML = '';
        } else {
            msg.textContent = this.t('refreshing', '刷新中…');
        }

        const pid = projectSel ? parseInt(projectSel.value, 10) || 0 : 0;
        const status = statusSel ? statusSel.value : '';
        const q = (this.root.querySelector('#taskQ') || {}).value || '';
        const pageSize = 50;
        const page = Math.max(1, this._taskPage || 1);
        let qs = '?limit=' + pageSize + '&offset=' + ((page - 1) * pageSize);
        if (pid > 0) qs += '&project_id=' + pid;
        if (status) qs += '&status=' + encodeURIComponent(status);
        if (q.trim()) qs += '&q=' + encodeURIComponent(q.trim());

        // 展开态快照：审批/刷新后重建列表时恢复已展开的任务详情行
        const expandedIds = {};
        tbody.querySelectorAll('tr.tm-task-detail-row').forEach(function (d) {
            if (d.style.display !== 'none' && d._ownerTaskId) expandedIds[d._ownerTaskId] = true;
        });

        Promise.all([
            apiGet(this.taskApi + '/tasks' + qs),
            this.ensureRoles(),
            this.ensureProjects(),
        ]).then(function (results) {
            const res = results[0];
            msg.textContent = '';
            msg.className = 'tm-msg';
            if (!res || !res.success) {
                msg.textContent = self.t('loadFailed', '加载失败：') + ((res && res.msg) || '');
                msg.className = 'tm-msg err';
                return;
            }
            self.fillTaskProjectOptions(projectSel);
            const tasks = res.tasks || [];
            const total = parseInt(res.total || 0, 10) || tasks.length;
            // 总数不足一页但当前页越界（如删除后）→ 回退到最后一页重拉
            const totalPages = Math.max(1, Math.ceil(total / pageSize));
            if (page > totalPages && total > 0) {
                self._taskPage = totalPages;
                self.loadTasks();
                return;
            }
            self._taskPage = page;
            self._taskTotal = total;
            tbody.innerHTML = '';
            // 勾选态随列表重建清空（跨页勾选不保留，避免批量误操作）
            self._taskChecked = {};
            self.paintTaskBatchBar();
            const checkAll = self.root.querySelector('#taskCheckAll');
            if (checkAll) checkAll.checked = false;
            if (!tasks.length) {
                const tr = el('tr');
                const td = el('td', 'tm-empty');
                td.appendChild(el('div', '', self.t('noData', '暂无数据')));
                td.appendChild(el('div', 'tm-empty-hint', self.t('noTaskHint', '在聊天页 @角色 派单，或在流程页运行流程后任务会出现在这里')));
                td.colSpan = 8;
                tr.appendChild(td);
                tbody.appendChild(tr);
            } else {
                const rowByTaskId = {};
                tasks.forEach(function (tk) {
                    const row = self.taskRow(tk);
                    tbody.appendChild(row);
                    // BUG-04：行点击展开详情——占位行先入表，展开时再拉全量
                    const detail = el('tr', 'tm-task-detail-row');
                    detail.style.display = 'none';
                    detail._ownerTaskId = tk.task_id;
                    const detailTd = el('td');
                    detailTd.colSpan = 8;
                    detail.appendChild(detailTd);
                    row._detailRow = detail;
                    tbody.appendChild(detail);
                    rowByTaskId[tk.task_id] = row;
                });
                // 恢复展开态（任务仍在列表中才恢复）
                Object.keys(expandedIds).forEach(function (id) {
                    const row = rowByTaskId[id];
                    if (row) self.toggleTaskDetail(parseInt(id, 10), row);
                });
            }
            self.renderTaskPager(total, page, pageSize);
        }).catch(function (e) {
            msg.textContent = self.t('loadFailed', '加载失败：') + (e && e.message ? e.message : e);
            msg.className = 'tm-msg err';
        });
    };

    /* 任务分页条：‹ 1 2 3 … › + 「共 N 条」信息 */
    TeamApp.prototype.renderTaskPager = function (total, page, pageSize) {
        const wrap = this.root.querySelector('#taskPager');
        if (!wrap) return;
        const pages = Math.max(1, Math.ceil(total / pageSize));
        wrap.innerHTML = '';
        if (pages <= 1) { wrap.hidden = true; return; }
        wrap.hidden = false;
        const self = this;
        const mkBtn = function (label, target, opts) {
            opts = opts || {};
            const b = el('button', opts.active ? 'active' : '', label);
            b.type = 'button';
            if (opts.disabled) b.disabled = true;
            b.addEventListener('click', function () { self.goTaskPage(target); });
            return b;
        };
        wrap.appendChild(mkBtn('‹', page - 1, { disabled: page <= 1 }));
        // 页码窗口：首尾 + 当前附近 2 页，其余省略号
        const nums = [];
        for (let p = 1; p <= pages; p++) {
            if (p === 1 || p === pages || Math.abs(p - page) <= 2) nums.push(p);
        }
        let prev = 0;
        nums.forEach(function (p) {
            if (p - prev > 1) wrap.appendChild(el('span', '', '…'));
            wrap.appendChild(mkBtn(String(p), p, { active: p === page }));
            prev = p;
        });
        wrap.appendChild(mkBtn('›', page + 1, { disabled: page >= pages }));
        const info = el('span', 'tm-pager-info',
            '第 ' + page + '/' + pages + ' 页 · 共 ' + total + ' 条');
        wrap.appendChild(info);
    };

    TeamApp.prototype.goTaskPage = function (page) {
        const totalPages = Math.max(1, Math.ceil(((parseInt(this._taskTotal || 0, 10)) || 0) / 50));
        page = Math.max(1, Math.min(totalPages, page));
        if (page === this._taskPage) return;
        this._taskPage = page;
        this.loadTasks();
    };

    /* 批量审批条：有勾选时显示「已选 N 项」+ 批量批准/拒绝 */
    TeamApp.prototype.paintTaskBatchBar = function () {
        const bar = this.root.querySelector('#taskBatchBar');
        const cnt = this.root.querySelector('#taskBatchCount');
        if (!bar || !cnt) return;
        const checked = this._taskChecked || {};
        const n = Object.keys(checked).filter(function (k) { return checked[k]; }).length;
        if (n <= 0) { bar.hidden = true; return; }
        bar.hidden = false;
        cnt.textContent = '已选 ' + n + ' 项待审批任务';
    };

    TeamApp.prototype.checkedTaskIds = function () {
        const checked = this._taskChecked || {};
        return Object.keys(checked).filter(function (k) { return checked[k]; })
            .map(function (k) { return parseInt(k, 10); });
    };

    /* 批量审批：逐条 POST（无批量端点），完成后刷新列表 */
    TeamApp.prototype.batchTaskAction = function (action) {
        const self = this;
        const ids = this.checkedTaskIds();
        if (!ids.length) return;
        const label = action === 'approve' ? '批准' : '拒绝';
        const bar = this.root.querySelector('#taskBatchBar');
        const btns = bar ? bar.querySelectorAll('.tm-btn') : [];
        const runBatch = function () {
            let done = 0, failed = 0;
            const next = function (i) {
                if (i >= ids.length) {
                    btns.forEach(function (b) { b.disabled = false; });
                    notify('批量' + label + '完成：成功 ' + done + '，失败 ' + failed, failed ? 'warn' : 'success');
                    self.loadTasks();
                    return;
                }
                apiPost(self.taskApi + '/' + action, { task_id: ids[i] }).then(function (res) {
                    if (res && res.success) done++; else failed++;
                }).catch(function () { failed++; }).then(function () { next(i + 1); });
            };
            next(0);
        };
        this.confirmDialog('确定' + label + '选中的 ' + ids.length + ' 个任务？', function () {
            btns.forEach(function (b) { b.disabled = true; });
            runBatch();
        });
    };

    TeamApp.prototype.fillTaskProjectOptions = function (sel) {
        if (!sel) return;
        const cur = sel.value;
        sel.innerHTML = '';
        const all = el('option', '', '全部项目');
        all.value = '0';
        sel.appendChild(all);
        this.projects.forEach(function (p) {
            const o = el('option', '', p.name || p.project_key || ('#' + p.project_id));
            o.value = String(p.project_id);
            sel.appendChild(o);
        });
        sel.value = cur || '0';
    };

    TeamApp.prototype.taskRow = function (tk) {
        const self = this;
        const tr = el('tr', 'clickable');
        // 批量勾选列：仅待审批任务可勾（其他状态禁用）
        const chkTd = el('td');
        if (tk.status === 'awaiting_approval') {
            const chk = el('input');
            chk.type = 'checkbox';
            chk.className = 'tm-task-check';
            chk.dataset.taskId = tk.task_id;
            chk.addEventListener('click', function (ev) { ev.stopPropagation(); });
            chk.addEventListener('change', function () {
                self._taskChecked = self._taskChecked || {};
                self._taskChecked[tk.task_id] = chk.checked;
                self.paintTaskBatchBar();
                const all = self.root.querySelector('#taskCheckAll');
                if (all) {
                    const boxes = self.root.querySelectorAll('.tm-task-check');
                    let allChecked = boxes.length > 0;
                    boxes.forEach(function (b) { if (!b.checked) allChecked = false; });
                    all.checked = allChecked;
                }
            });
            chkTd.appendChild(chk);
        }
        tr.appendChild(chkTd);
        tr.appendChild(el('td', 'tm-mono', tk.task_id));
        tr.appendChild(el('td', '', this.projectName(tk.project_id)));
        // 指派列中文优先（BUG-142）：agent_code 是实例技术标识（role_ops_controller 族裸机码），
        // 用户认人靠的是角色中文名；实例身份差异放 title tooltip 保留技术可查性，roleMap 缺失退化原值不吞错
        const roleZh = this.roleName(tk.assignee_role_id);
        const whoTd = el('td', '', (roleZh && roleZh.charAt(0) !== '#') ? roleZh : (tk.assignee_agent_code || roleZh));
        if (tk.assignee_agent_code) whoTd.title = '实例：' + tk.assignee_agent_code;
        tr.appendChild(whoTd);
        const promptTd = el('td');
        // BUG-371（2026-12-04 R261）：slice 硬裁无声截断——text-overflow:clip 无省略
        // 号、零 title，用户无从分辨「文案本身就这么短」还是「被裁了」，失败任务
        // 80 字卡点恰切掉错误根因。修法：截断显式补省略号 + title 全文悬停可读。
        const promptTxt = tk.prompt || '';
        const promptDiv = el('div', 'tm-task-prompt', promptTxt.length > 80 ? promptTxt.slice(0, 80) + '…' : promptTxt);
        if (promptTxt.length > 80) promptDiv.title = promptTxt;
        promptTd.appendChild(promptDiv);
        if (tk.error) {
            const errTxt = String(tk.error);
            const errDiv = el('div', 'tm-mono', errTxt.length > 80 ? errTxt.slice(0, 80) + '…' : errTxt);
            if (errTxt.length > 80) errDiv.title = errTxt;
            promptTd.appendChild(errDiv);
        }
        tr.appendChild(promptTd);
        const stTd = el('td');
        stTd.appendChild(taskStatusBadge(tk.status));
        tr.appendChild(stTd);
        tr.appendChild(el('td', 'tm-mono tm-nowrap', fmtTimeShort(tk.created_time)));
        const actTd = el('td');
        const act = el('div', 'tm-actions');
        if (tk.status === 'awaiting_approval') {
            const ok = el('button', 'tm-btn sm primary', self.t('approve', '批准'));
            ok.type = 'button';
            ok.addEventListener('click', function (ev) { ev.stopPropagation(); self.approveTask(tk.task_id, ok); });
            const no = el('button', 'tm-btn sm', self.t('reject', '拒绝'));
            no.type = 'button';
            no.addEventListener('click', function (ev) { ev.stopPropagation(); self.rejectTask(tk.task_id, no); });
            act.appendChild(ok);
            act.appendChild(no);
        }
        if (tk.status === 'failed' || tk.status === 'cancelled') {
            const retry = el('button', 'tm-btn sm', self.t('retry', '重试'));
            retry.type = 'button';
            retry.addEventListener('click', function (ev) { ev.stopPropagation(); self.retryTask(tk.task_id, retry); });
            act.appendChild(retry);
        }
        actTd.appendChild(act);
        tr.appendChild(actTd);
        // BUG-04：行点击展开/收起详情
        tr.addEventListener('click', function () { self.toggleTaskDetail(tk.task_id, tr); });
        return tr;
    };

    /* BUG-04：任务行展开——懒拉 detail 接口，全量 prompt/终稿/错误/时间线 */
    TeamApp.prototype.toggleTaskDetail = function (taskId, tr) {
        const self = this;
        const detail = tr._detailRow;
        if (!detail) return;
        if (detail.style.display !== 'none') {
            detail.style.display = 'none';
            return;
        }
        detail.style.display = '';
        const td = detail.firstChild;
        td.innerHTML = '';
        td.appendChild(el('div', 'tm-mono', self.t('loading', '加载中…')));
        if (tr._detailData) {
            self.renderTaskDetail(td, tr._detailData);
            return;
        }
        apiGet(this.taskApi + '/detail?task_id=' + taskId).then(function (res) {
            td.innerHTML = '';
            if (!res || !res.success || !res.task) {
                td.appendChild(el('div', 'tm-msg err', self.t('loadFailed', '加载失败：') + ((res && res.msg) || '')));
                return;
            }
            tr._detailData = res.task;
            self.renderTaskDetail(td, res.task);
        }).catch(function (e) {
            td.innerHTML = '';
            td.appendChild(el('div', 'tm-msg err', self.t('loadFailed', '加载失败：') + (e && e.message ? e.message : e)));
        });
    };

    TeamApp.prototype.renderTaskDetail = function (td, tk) {
        const self = this;
        const box = el('div', 'tm-task-detail');

        // 元信息行
        // BUG-137（2026-11-30 R61）：裸英文/机器串歼灭——
        // ①delivery 键裸英文+sync/queue/interrupt 原值直渲 → i18n 标签+档位中文映射；
        // ②发起人 type:id 机器拼接（agent:manager）→ 类型中文+id 空格分隔；
        // ③同行创建/开始/结束三种时间两种格式（fmtTimeShort vs fmtTime 混排）→ 统一短格式
        //   （详情面板横排空间稀缺，同年省略年份与表格列口径一致，跨年仍带全量年份）。
        const DELIVERY_TXT = {
            sync: self.t('deliverySync', '同步'),
            queue: self.t('deliveryQueue', '队列'),
            interrupt: self.t('deliveryInterrupt', '打断')
        };
        const CB_TYPE_TXT = {
            agent: self.t('cbAgent', '智能体'),
            user: self.t('cbUser', '用户'),
            system: self.t('cbSystem', '系统'),
            patrol: self.t('cbPatrol', '巡检')
        };
        const cbType = CB_TYPE_TXT[tk.created_by_type] || tk.created_by_type || '—';
        const cbDisplay = cbType + (tk.created_by_id ? ' ' + tk.created_by_id : '');
        const meta = el('div', 'tm-task-detail-meta');
        [
            [self.t('status', '状态'), TASK_STATUS_TXT[tk.status] || tk.status || '—'],
            [self.t('delivery', '交付'), DELIVERY_TXT[tk.delivery_mode] || tk.delivery_mode || '—'],
            [self.t('session', '会话'), tk.session_id || '—'],
            [self.t('instanceSession', '实例会话'), tk.instance_session_id || '—'],
            [self.t('createdBy', '发起人'), cbDisplay],
            [self.t('created', '创建'), fmtTimeShort(tk.created_time)],
            [self.t('started', '开始'), fmtTimeShort(tk.started_time)],
            [self.t('finished', '结束'), fmtTimeShort(tk.finished_time)],
        ].forEach(function (kv) {
            const item = el('span', 'tm-task-detail-kv');
            item.appendChild(el('span', 'k', kv[0]));
            item.appendChild(el('span', 'v', String(kv[1])));
            meta.appendChild(item);
        });
        box.appendChild(meta);

        // 完整 prompt
        const pTitle = el('div', 'tm-task-detail-h', self.t('promptFull', '任务指令（完整）'));
        const pre = el('pre', 'tm-task-detail-pre');
        pre.textContent = tk.prompt || '—';
        box.appendChild(pTitle);
        box.appendChild(pre);

        // 错误
        if (tk.error) {
            const eTitle = el('div', 'tm-task-detail-h err', self.t('error', '错误'));
            const ePre = el('pre', 'tm-task-detail-pre err');
            ePre.textContent = String(tk.error);
            box.appendChild(eTitle);
            box.appendChild(ePre);
        }

        // 终稿/结果（截断防爆屏）
        // BUG-122（2026-11-30 R53）：result_json 主流形态是 {"content": "markdown 汇报"}
        // 包装，裸 JSON 直渲把 \n 转义串整墙拍给用户——长汇报完全不可读。解析提取
        // content 正文（markdown 原文可读性远高于转义串），非 content 余键以紧凑
        // JSON 附加展示；解析失败退化原文渲染。
        if (tk.result_json) {
            const rTitle = el('div', 'tm-task-detail-h', self.t('result', '执行结果'));
            box.appendChild(rTitle);
            const rawTxt = String(tk.result_json);
            let content = null;
            let restKeys = null;
            try {
                const parsed = JSON.parse(rawTxt);
                if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
                    if (typeof parsed.content === 'string') {
                        content = parsed.content;
                        const rest = {};
                        Object.keys(parsed).forEach(function (k) {
                            if (k !== 'content' && parsed[k] !== null && parsed[k] !== '' && parsed[k] !== undefined) {
                                rest[k] = parsed[k];
                            }
                        });
                        if (Object.keys(rest).length) {
                            restKeys = JSON.stringify(rest, null, 1);
                        }
                    }
                }
            } catch (e) { /* 非 JSON 原样渲染 */ }
            const mainTxt = content !== null ? content : rawTxt;
            const truncated = mainTxt.length > 3000;
            const shownTxt = truncated ? mainTxt.slice(0, 3000) : mainTxt;
            // BUG-135（2026-11-30 R60）：任务执行结果主流形态是 markdown 汇报
            // （巡检报告/完工汇报天然 **标题** + 列表 + 引用结构）——textContent
            // 原文直渲把 `**` `#` `|` 记号墙拍给用户，长汇报结构性内容完全不可读。
            // 同文件 renderMarkdown（REQ-076 产出物预览）纯 DOM 构建不碰 innerHTML
            // 的安全渲染器就位却未接线——结果正文接线同款渲染，解析失败/纯文本
            // 退化 pre 原文（渲染器对无标记文本输出等价段落，无回归风险）。
            const looksMarkdown = /(^|\n)\s{0,3}(#{1,6}\s|[-*+]\s|\d+[.)]\s|>\s|\|.*\||```)|\*\*[^*\n]+\*\*|`[^`\n]+`/.test(shownTxt);
            if (looksMarkdown) {
                const rMd = el('div', 'tm-task-detail-md');
                renderMarkdown(shownTxt, rMd);
                box.appendChild(rMd);
                if (truncated) {
                    box.appendChild(el('div', 'tm-task-detail-trunc', '…[' + self.t('truncated', '已截断') + ']'));
                }
            } else {
                const rPre = el('pre', 'tm-task-detail-pre');
                rPre.textContent = truncated ? shownTxt + '\n…[' + self.t('truncated', '已截断') + ']' : shownTxt;
                box.appendChild(rPre);
            }
            if (restKeys) {
                const restPre = el('pre', 'tm-task-detail-pre tm-mono');
                restPre.textContent = restKeys.length > 800 ? restKeys.slice(0, 800) + '\n…' : restKeys;
                box.appendChild(restPre);
            }
        }

        td.innerHTML = '';
        td.appendChild(box);
    };

    /* BUG-08：失败/取消任务重试（team 页同口径，与聊天抽屉一致） */
    TeamApp.prototype.retryTask = function (taskId, btn) {
        const self = this;
        btn.disabled = true;
        apiPost(this.taskApi + '/retry', { task_id: taskId }).then(function (res) {
            if (res && res.success) {
                notify(self.t('retryOk', '已重新入队 #') + (res.task_id || ''), 'success');
                self.loadTasks();
            } else {
                btn.disabled = false;
                notify((res && res.msg) || 'retry failed');
            }
        }).catch(function () {
            btn.disabled = false;
            notify('retry failed');
        });
    };

    TeamApp.prototype.approveTask = function (taskId, btn) {
        const self = this;
        btn.disabled = true;
        apiPost(this.taskApi + '/approve', { task_id: taskId }).then(function (res) {
            if (res && res.success) {
                notify(self.t('approveOk', '已批准 #') + taskId, 'success');
                self.loadTasks();
            } else {
                btn.disabled = false;
                notify((res && res.msg) || 'approve failed');
            }
        }).catch(function () {
            btn.disabled = false;
            notify('approve failed');
        });
    };

    TeamApp.prototype.rejectTask = function (taskId, btn) {
        const self = this;
        btn.disabled = true;
        apiPost(this.taskApi + '/reject', { task_id: taskId }).then(function (res) {
            if (res && res.success) {
                notify(self.t('rejectOk', '已拒绝 #') + taskId, 'success');
                self.loadTasks();
            } else {
                btn.disabled = false;
                notify((res && res.msg) || 'reject failed');
            }
        }).catch(function () {
            btn.disabled = false;
            notify('reject failed');
        });
    };

    /* ================= 监控 ================= */

    TeamApp.prototype.loadMonitor = function (quiet) {
        const self = this;
        const days = (this.root.querySelector('#monDays') || {}).value || '7';
        const msg = this.root.querySelector('#monMsg');
        if (!quiet) msg.textContent = this.t('loading', '加载中…');
        Promise.all([
            apiGet(this.monitorApi + '/overview'),
            apiGet(this.monitorApi + '/projects?days=' + days),
            apiGet(this.monitorApi + '/roles?days=' + days),
            apiGet(this.monitorApi + '/traces?limit=30&days=' + days),
        ]).then(function (results) {
            msg.textContent = '';
            const now = new Date();
            const hh = String(now.getHours()).padStart(2, '0');
            const mm = String(now.getMinutes()).padStart(2, '0');
            self._monUpdatedAt = hh + ':' + mm;
            self.paintMonUpdated();
            const overview = (results[0] && results[0].data) || {};
            const projects = ((results[1] && results[1].data) || {}).rows || [];
            const roles = ((results[2] && results[2].data) || {}).rows || [];
            const traces = ((results[3] && results[3].data) || {}).rows || [];
            self.renderMonitorOverview(overview);
            // BUG-137 同族（2026-11-30 R61）：project_id=0 的无归属聚合行（API v1 直调/无项目绑定会话）
            // 服务端对零归属行直接吐 project_name="#0"——裸 ID 对用户无意义，显式标注「（未归属）」。
            // 判定以 project_id 为权威（服务端 #0 占位串不可信）。
            self.renderMonitorMatrix('monProjects', projects, function (r) {
                if (parseInt(r.project_id, 10) <= 0) return self.t('unattributed', '（未归属）');
                return r.project_name || ('#' + r.project_id);
            });
            self.renderMonitorMatrix('monRoles', roles, function (r) { return r.role_name || ('#' + r.role_id); });
            self.renderTraces(traces);
        }).catch(function (e) {
            if (!quiet) {
                msg.textContent = self.t('loadFailed', '加载失败：') + (e && e.message ? e.message : e);
                msg.className = 'tm-msg err';
            }
        });
    };

    /* 「最后更新于」指示：挂在刷新按钮右侧，轮询静默刷新时也能感知数据新鲜度 */
    TeamApp.prototype.paintMonUpdated = function () {
        let el = this.root.querySelector('#monUpdated');
        if (!el) {
            el = document.createElement('span');
            el.id = 'monUpdated';
            el.className = 'tm-hint';
            el.style.cssText = 'font-size:11.5px;color:var(--tm-text-3);margin-left:2px';
            const btn = this.root.querySelector('#monReload');
            if (btn && btn.parentNode) btn.parentNode.appendChild(el);
            else return;
        }
        el.textContent = '· ' + (this.t('updatedAt', '更新于') || '更新于') + ' ' + (this._monUpdatedAt || '--:--');
    };

    TeamApp.prototype.renderMonitorOverview = function (o) {
        // BUG-144：self 必须在本函数声明——告警卡点击监听器引用 self.toggleAlertDetail，
        // 缺失时每次点击静默 ReferenceError，「点击查看告警明细」承诺永远落空
        const self = this;
        const box = this.root.querySelector('#monCards');
        // 轮询重建卡片时同步清掉旧告警明细（明细挂在 monCards 兄弟位，不在 innerHTML 内）
        const oldDetail = this.root.querySelector('#monAlertDetail');
        if (oldDetail) oldDetail.remove();
        box.innerHTML = '';
        const agents = o.agents || {};
        const running = o.running || {};
        const usage = o.usage_today || {};
        const usage7 = o.usage_7d || {};
        const alerts = o.alerts || [];
        const cards = [
            ['角色', agents.roles_enabled + '/' + agents.roles_total, '启用/总数'],
            ['项目', agents.projects_active, '活跃项目'],
            ['会话', agents.sessions_today + '/' + agents.sessions_total, '今日/总数'],
            ['运行中', (running.tasks || 0) + ' 任务 · ' + (running.flow_runs || 0) + ' 流程', ''],
            ['待审批', running.tasks_awaiting_approval || 0, ''],
            ['今日 tokens', fmtNum(usage.total_tokens || 0), '调用 ' + (usage.calls || 0) + ' · 失败率 ' + (usage.failure_rate || 0) + '%'],
            // BUG-332（2026-12-03 R208）：成本 canon USD——厂商价格单全谱系 currency:USD
            ['今日成本', '$' + fmtCost(usage.cost || 0), '7d $' + fmtCost(usage7.cost || 0)],
            ['告警', alerts.length, '巡检深转 ' + ((o.patrol || {}).deep_alerts || 0)],
        ];
        cards.forEach(function (c, idx) {
            const card = el('div', 'tm-stat');
            card.appendChild(el('div', 'k', c[0]));
            card.appendChild(el('div', 'v', String(c[1])));
            card.appendChild(el('div', 's', c[2] || ''));
            // 告警卡可点击展开明细（idx=7 为告警位）
            if (idx === 7 && alerts.length) {
                card.style.cursor = 'pointer';
                card.title = '点击查看告警明细';
                card.addEventListener('click', function () { self.toggleAlertDetail(alerts); });
            }
            box.appendChild(card);
        });
    };

    /* 告警明细：monCards 下方插入/移除明细卡，列出每条告警的摘要与时间 */
    TeamApp.prototype.toggleAlertDetail = function (alerts) {
        const self = this;
        const box = this.root.querySelector('#monCards');
        let detail = this.root.querySelector('#monAlertDetail');
        if (detail) { detail.remove(); return; }
        detail = el('div', 'tm-card');
        detail.id = 'monAlertDetail';
        const head = el('div', 'tm-card-h', this.t('alerts', '告警明细') + '（' + alerts.length + '）');
        detail.appendChild(head);
        const body = el('div', 'tm-card-b');
        alerts.forEach(function (a) {
            const row = el('div', 'tm-alert-row');
            row.appendChild(el('span', 'tm-alert-type', a.type || ''));
            row.appendChild(el('span', 'tm-alert-summary', a.summary || ''));
            row.appendChild(el('span', 'tm-alert-time', a.at ? new Date(a.at * 1000).toLocaleString() : ''));
            body.appendChild(row);
        });
        detail.appendChild(body);
        box.parentNode.insertBefore(detail, box.nextSibling);
    };

    /* 监控矩阵：存原始行 + 排序状态，表头点击排序后重绘（轮询刷新不丢排序） */
    TeamApp.prototype.renderMonitorMatrix = function (tbodyId, rows, nameFn) {
        const tbody = this.root.querySelector('#' + tbodyId);
        if (!tbody) return;
        if (!this._monMatrix) this._monMatrix = {};
        this._monMatrix[tbodyId] = { rows: (rows || []).slice(), nameFn: nameFn };
        this.paintMonitorMatrix(tbodyId);
        // 表头排序绑定（每表一次）
        const table = tbody.closest('table');
        if (table && !table.dataset.sortBound) {
            table.dataset.sortBound = '1';
            const self = this;
            table.querySelectorAll('th.tm-sortable').forEach(function (th) {
                th.addEventListener('click', function () {
                    const data = self._monMatrix && self._monMatrix[tbodyId];
                    if (!data) return;
                    const col = th.dataset.col;
                    const st = data.sort || { key: '', dir: 1 };
                    // 名称列默认升序，数值列默认降序（大者在前）
                    const defDir = col === 'name' ? 1 : -1;
                    const dir = (st.key === col) ? -st.dir : defDir;
                    data.sort = { key: col, dir: dir };
                    self.paintMonitorMatrix(tbodyId);
                });
            });
        }
    };

    TeamApp.prototype.paintMonitorMatrix = function (tbodyId) {
        const self = this;
        const tbody = this.root.querySelector('#' + tbodyId);
        const data = this._monMatrix && this._monMatrix[tbodyId];
        if (!tbody || !data) return;
        let rows = data.rows.slice();
        const sort = data.sort;
        if (sort && sort.key) {
            const valOf = {
                name: function (r) { return String(data.nameFn(r)).toLowerCase(); },
                calls: function (r) { return parseFloat(r.calls) || 0; },
                failed: function (r) { return parseFloat(r.failed) || 0; },
                tokens: function (r) { return parseFloat(r.total_tokens) || 0; },
                cost: function (r) { return parseFloat(r.cost) || 0; },
                failrate: function (r) { return parseFloat(r.failure_rate) || 0; },
            }[sort.key];
            if (valOf) {
                rows.sort(function (a, b) {
                    const va = valOf(a), vb = valOf(b);
                    if (typeof va === 'string') return va.localeCompare(vb, 'zh') * sort.dir;
                    return (va - vb) * sort.dir;
                });
            }
        }
        tbody.innerHTML = '';
        // 同步表头升/降序指示
        const table = tbody.closest('table');
        if (table && sort && sort.key) {
            table.querySelectorAll('th.tm-sortable').forEach(function (h) {
                h.classList.remove('asc', 'desc');
                if (h.dataset.col === sort.key) h.classList.add(sort.dir > 0 ? 'asc' : 'desc');
            });
        }
        if (!rows.length) {
            const tr = el('tr');
            const td = el('td', 'tm-empty', this.t('noData', '暂无数据'));
            td.colSpan = 6;
            tr.appendChild(td);
            tbody.appendChild(tr);
            return;
        }
        rows.forEach(function (r) {
            const tr = el('tr');
            tr.appendChild(el('td', '', data.nameFn(r)));
            tr.appendChild(el('td', '', fmtNum(r.calls)));
            tr.appendChild(el('td', '', fmtNum(r.failed)));
            tr.appendChild(el('td', '', fmtNum(r.total_tokens)));
            tr.appendChild(el('td', 'tm-mono', '$' + fmtCost(r.cost)));
            // 失败率阈值着色：>5% 红、>0% 黄、0 绿——一眼识别异常行
            const failRate = parseFloat(r.failure_rate || 0);
            const failTd = el('td', '', (r.failure_rate || 0) + '%');
            if (failRate > 5) failTd.style.color = 'var(--tm-err)';
            else if (failRate > 0) failTd.style.color = 'var(--tm-warn)';
            else failTd.style.color = 'var(--tm-ok)';
            tr.appendChild(failTd);
            tbody.appendChild(tr);
        });
    };

    /* 轨迹事件类型中文标签：监控页「类型」列不再裸显 turn_done/llm_call 等枚举 */
    const TRACE_KIND_LABELS = {
        turn_start: '回合开始', turn_done: '回合完成', turn_failed: '回合失败',
        mention_dispatch: '团队派单', llm_call: '模型调用', tool_call: '工具调用',
        flow_node_start: '流程节点·开始', flow_node_done: '流程节点·完成', flow_node_failed: '流程节点·失败',
        patrol_deep: '巡检深转', patrol_deep_failed: '巡检深转失败',
        monitor_alert: '监控告警', monitor_report: '监控日报',
        reflection: '智能体反思', sop_recorded: 'SOP 记录',
        trajectory: '轨迹', usage: '用量',
    };
    /* event_* 细粒度内部事件族（BUG-368）：event_tool_after 2 天 436 例占轨迹 58%，
       此前漏出立法全裸机码。逐键映射 + event_ 前缀归一化双保险 */
    const TRACE_EVENT_LABELS = {
        event_tool_after: '工具执行', event_tool_error: '工具失败',
        event_turn_start: '回合开始', event_turn_end: '回合完成',
        event_turn_error: '回合异常', event_turn_before_finish: '输出校验',
        event_llm_failover: '模型降级', event_llm_retry: '模型重试',
    };
    function traceKindLabel(r) {
        const key = r.event_kind || r.kind || '';
        if (TRACE_KIND_LABELS[key]) return TRACE_KIND_LABELS[key];
        if (TRACE_EVENT_LABELS[key]) return TRACE_EVENT_LABELS[key];
        // event_ 前缀归一化兜底：剥前缀命中主表（如 event_turn_done → 回合完成）
        if (key.indexOf('event_') === 0) {
            const bare = key.slice(6);
            if (TRACE_KIND_LABELS[bare]) return TRACE_KIND_LABELS[bare];
        }
        if (r.kind === 'tool_call' && key) return '工具·' + key;
        return key || '—';
    }

    TeamApp.prototype.renderTraces = function (rows) {
        const tbody = this.root.querySelector('#monTraces');
        if (!tbody) return;
        tbody.innerHTML = '';
        if (!rows.length) {
            const tr = el('tr');
            const td = el('td', 'tm-empty', this.t('noData', '暂无数据'));
            td.colSpan = 6;
            tr.appendChild(td);
            tbody.appendChild(tr);
            return;
        }
        rows.forEach(function (r) {
            const tr = el('tr');
            tr.appendChild(el('td', 'tm-mono tm-nowrap', fmtTimeShort(r.at)));
            tr.appendChild(el('td', '', traceKindLabel(r)));
            tr.appendChild(el('td', '', (r.summary || '').slice(0, 120)));
            tr.appendChild(el('td', '', r.total_tokens ? fmtNum(r.total_tokens) : '—'));
            tr.appendChild(el('td', 'tm-mono', r.cost ? '$' + fmtCost(r.cost) : '—'));
            tr.appendChild(el('td', 'tm-mono', r.duration_ms ? (r.duration_ms + 'ms') : '—'));
            tbody.appendChild(tr);
        });
    };

    /* ================= 流程 ================= */

    TeamApp.prototype.flowWorkBadge = function (f) {
        const st = f.stats || {};
        const running = parseInt(st.running_count || 0, 10) || 0;
        if ((f.status === 'active' || f.status === 'enabled') && running > 0) {
            return el('span', 'tm-badge info', '工作中 ×' + running);
        }
        if (f.status === 'active' || f.status === 'enabled') {
            return el('span', 'tm-badge', '空闲');
        }
        return el('span', 'tm-badge warn', '未启用');
    };

    TeamApp.prototype.flowAgentText = function (f) {
        const st = f.stats || {};
        const active = parseInt(st.active_agent_count || 0, 10) || 0;
        const total = parseInt(f.node_count || 0, 10) || 0;
        if (active > 0) return active + '/' + total + ' 在跑';
        return total > 0 ? ('0/' + total + ' 空闲') : '0 节点';
    };

    TeamApp.prototype.loadFlows = function () {
        const self = this;
        const tbody = this.root.querySelector('#flowRows');
        const msg = this.root.querySelector('#flowMsg');
        msg.textContent = this.t('loading', '加载中…');
        msg.className = 'tm-msg';
        tbody.innerHTML = '';
        Promise.all([
            apiGet(this.flowApi + '/flows'),
            this.ensureProjects(),
        ]).then(function (results) {
            const res = results[0];
            msg.textContent = '';
            if (!res || !res.success) {
                msg.textContent = self.t('loadFailed', '加载失败：') + ((res && res.msg) || '');
                msg.className = 'tm-msg err';
                return;
            }
            const flows = (res.data && res.data.flows) || [];
            flows.sort(function (a, b) {
                const aa = (a.status === 'active' || a.status === 'enabled') ? 0 : 1;
                const bb = (b.status === 'active' || b.status === 'enabled') ? 0 : 1;
                if (aa !== bb) return aa - bb;
                return (parseInt(b.updated_time || 0, 10) || 0) - (parseInt(a.updated_time || 0, 10) || 0);
            });
            if (!flows.length) {
                const tr = el('tr');
                const td = el('td', 'tm-empty', self.t('noData', '暂无数据'));
                td.colSpan = 9;
                tr.appendChild(td);
                tbody.appendChild(tr);
                return;
            }
            self._flowRows = {};
            self._flowRowEls = {};
            self._flowExpand = null;
            flows.forEach(function (f) {
                self._flowRows[f.flow_id] = f;
                const st = f.stats || {};
                const tr = el('tr', 'clickable flow-row');
                tr.appendChild(el('td', 'tm-mono', f.flow_id));

                const nameTd = el('td');
                nameTd.appendChild(el('div', 'tm-org-name', f.name || '—'));
                const sub = el('div', 'tm-org-desc', 'v' + (f.version || 0) + ' · ' + (parseInt(f.node_count || 0, 10) || 0) + ' 节点' + (f.description ? ' · ' + String(f.description).slice(0, 42) : ''));
                if (f.description) sub.title = f.description;
                nameTd.appendChild(sub);
                tr.appendChild(nameTd);

                tr.appendChild(el('td', '', self.projectName(f.project_id)));

                const stTd = el('td');
                stTd.appendChild(statusBadge(f.status));
                stTd.appendChild(document.createTextNode(' '));
                stTd.appendChild(self.flowWorkBadge(f));
                tr.appendChild(stTd);

                tr.appendChild(el('td', 'tm-mono', self.flowAgentText(f)));
                const usageText = fmtNum(st.total_tokens || 0) + ' tok' + ((parseFloat(st.total_cost || 0) > 0) ? (' · $' + fmtCost(st.total_cost)) : '');
                tr.appendChild(el('td', 'tm-mono', usageText));

                const outTd = el('td');
                const outBtn = el('button', 'tm-btn sm', '📦 ' + (parseInt(st.deliverable_count || 0, 10) || 0));
                outBtn.type = 'button';
                outBtn.title = '展开该流程产出';
                outBtn.addEventListener('click', function (ev) {
                    ev.stopPropagation();
                    self.toggleFlowExpand(f, tr, true);
                });
                outTd.appendChild(outBtn);
                tr.appendChild(outTd);

                const lastTd = el('td', 'tm-mono');
                if (st.last_run_at) {
                    lastTd.appendChild(el('div', '', fmtTime(st.last_run_at)));
                    const lb = statusBadge(st.last_run_status || '');
                    lastTd.appendChild(lb);
                } else {
                    lastTd.textContent = '未运行';
                }
                tr.appendChild(lastTd);

                const actTd = el('td');
                actTd.style.whiteSpace = 'nowrap';
                const a = el('a', 'tm-btn sm', self.t('openFlow', '打开编排'));
                a.href = (self.cfg.flowUrl || '/agent/frontend/flow') + '?flow_id=' + encodeURIComponent(f.flow_id);
                a.addEventListener('click', function (ev) { ev.stopPropagation(); });
                actTd.appendChild(a);
                actTd.appendChild(document.createTextNode(' '));
                actTd.appendChild(el('span', 'tm-hint', '▸'));
                tr.appendChild(actTd);

                tr.addEventListener('click', function () { self.toggleFlowExpand(f, tr, false); });
                self._flowRowEls[f.flow_id] = tr;
                tbody.appendChild(tr);
            });
        }).catch(function (e) {
            msg.textContent = self.t('loadFailed', '加载失败：') + (e && e.message ? e.message : e);
            msg.className = 'tm-msg err';
        });
    };

    TeamApp.prototype.toggleFlowExpand = function (f, tr, focusOutputs) {
        const self = this;
        if (this._flowExpand && this._flowExpand.id === f.flow_id) {
            this.collapseFlowExpand();
            return;
        }
        this.collapseFlowExpand();
        const expTr = el('tr', 'flow-expand-row');
        const td = el('td');
        td.colSpan = 9;
        td.appendChild(el('div', 'tm-empty', '加载运行与产出…'));
        expTr.appendChild(td);
        tr.parentNode.insertBefore(expTr, tr.nextSibling);
        tr.classList.add('dlv-row-open');
        this._flowExpand = { id: f.flow_id, tr: tr, expTr: expTr };
        Promise.all([
            apiGet(this.flowApi + '/runs?flow_id=' + encodeURIComponent(f.flow_id)),
            apiGet(this.flowApi + '/deliverables?flow_id=' + encodeURIComponent(f.flow_id) + '&limit=30'),
        ]).then(function (rs) {
            if (!self._flowExpand || self._flowExpand.id !== f.flow_id) return;
            const runs = rs[0] && rs[0].success && rs[0].data ? (rs[0].data.runs || []) : [];
            const deliverables = rs[1] && rs[1].success && rs[1].data ? (rs[1].data.deliverables || []) : [];
            self.renderFlowExpand(f, expTr, runs, deliverables, focusOutputs);
        }).catch(function () {
            if (!self._flowExpand || self._flowExpand.id !== f.flow_id) return;
            self.renderFlowExpand(f, expTr, [], [], focusOutputs);
        });
    };

    TeamApp.prototype.collapseFlowExpand = function () {
        if (!this._flowExpand) return;
        if (this._flowExpand.expTr && this._flowExpand.expTr.parentNode) {
            this._flowExpand.expTr.parentNode.removeChild(this._flowExpand.expTr);
        }
        if (this._flowExpand.tr) this._flowExpand.tr.classList.remove('dlv-row-open');
        this._flowExpand = null;
    };

    TeamApp.prototype.renderFlowExpand = function (f, expTr, runs, deliverables, focusOutputs) {
        const self = this;
        const st = f.stats || {};
        const td = expTr.querySelector('td');
        td.innerHTML = '';
        const card = el('div', 'tm-card dlv-expand-card');
        const head = el('div', 'tm-card-h');
        head.appendChild(el('span', '', '流程 #' + f.flow_id + ' · ' + (f.name || '')));
        head.appendChild(statusBadge(f.status));
        head.appendChild(this.flowWorkBadge(f));
        const closeBtn = el('button', 'tm-btn sm', '收起');
        closeBtn.type = 'button';
        closeBtn.addEventListener('click', function () { self.collapseFlowExpand(); });
        head.appendChild(closeBtn);
        card.appendChild(head);
        const body = el('div', 'tm-card-b');

        const summary = el('div');
        summary.style.cssText = 'display:flex;flex-wrap:wrap;gap:8px 18px;margin-bottom:12px;font-size:13px';
        [
            ['项目', this.projectName(f.project_id)],
            ['智能体', this.flowAgentText(f)],
            ['运行', (parseInt(st.run_count || 0, 10) || 0) + ' 次 / 进行中 ' + (parseInt(st.running_count || 0, 10) || 0)],
            ['消耗', fmtNum(st.total_tokens || 0) + ' tok' + ((parseFloat(st.total_cost || 0) > 0) ? (' · $' + fmtCost(st.total_cost)) : '')],
            ['产出', (parseInt(st.deliverable_count || 0, 10) || 0) + ' 项'],
            ['最近运行', st.last_run_at ? (fmtTime(st.last_run_at) + ' · ' + (st.last_run_status || '—')) : '未运行'],
        ].forEach(function (pair) {
            const x = el('span');
            x.appendChild(el('b', '', pair[0] + '：'));
            x.appendChild(document.createTextNode(pair[1]));
            summary.appendChild(x);
        });
        body.appendChild(summary);

        const activeRuns = runs.filter(function (r) { return ['queued', 'running', 'awaiting_approval'].indexOf(r.status) >= 0; });
        const work = el('div', 'tm-msg');
        if (activeRuns.length) {
            work.textContent = '正在工作：' + activeRuns.map(function (r) { return 'run#' + r.run_id + '(' + (r.status || '') + ')'; }).join('、');
            work.className = 'tm-msg';
        } else {
            work.textContent = '当前没有正在工作的智能体；启用 ≠ 运行中。';
        }
        body.appendChild(work);

        const grid = document.createElement('div');
        grid.style.cssText = 'display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px';

        const runBox = el('div', 'tm-card');
        runBox.appendChild(el('div', 'tm-card-h', '最近运行'));
        const runBody = el('div', 'tm-card-b');
        if (!runs.length) {
            runBody.appendChild(el('div', 'tm-empty', '暂无运行'));
        } else {
            runs.slice(0, 6).forEach(function (r) {
                const row = el('div');
                row.style.cssText = 'display:flex;align-items:center;gap:8px;padding:5px 0;border-bottom:1px solid var(--tm-border-soft);font-size:12.5px';
                row.appendChild(el('span', 'tm-mono', 'run#' + r.run_id));
                row.appendChild(statusBadge(r.status));
                row.appendChild(el('span', 'tm-mono', fmtNum(r.tokens || 0) + ' tok'));
                row.appendChild(el('span', 'tm-mono', '📦' + (r.deliverable_count || 0)));
                row.appendChild(el('span', 'tm-muted', fmtTime(r.created_time)));
                if (parseInt(r.session_id || 0, 10) > 0) {
                    const sl = el('a', 'tm-badge info', '💬#' + r.session_id);
                    sl.href = (self.cfg.chatUrl || '/agent/frontend/chat') + '?session=' + encodeURIComponent(r.session_id);
                    row.appendChild(sl);
                }
                runBody.appendChild(row);
            });
        }
        runBox.appendChild(runBody);
        grid.appendChild(runBox);

        const outBox = el('div', 'tm-card');
        outBox.id = 'flowOutputsBox';
        outBox.appendChild(el('div', 'tm-card-h', '产出（点击直达）'));
        const outBody = el('div', 'tm-card-b');
        if (!deliverables.length) {
            outBody.appendChild(el('div', 'tm-empty', '暂无产出'));
        } else {
            deliverables.slice(0, 10).forEach(function (d) {
                const row = el('div');
                row.style.cssText = 'display:flex;align-items:center;gap:8px;padding:5px 0;border-bottom:1px solid var(--tm-border-soft);font-size:12.5px';
                row.appendChild(el('span', 'tm-mono', '#' + d.deliverable_id));
                row.appendChild(el('span', '', (d.name || '—').slice(0, 34)));
                row.appendChild(el('span', 'tm-muted', d.type || '—'));
                row.appendChild(statusBadge(effectiveDeliverableStatus(d)));
                if (d.publish_summary && parseInt(d.publish_summary.total, 10) > 0) {
                    row.appendChild(el('span', 'tm-muted', '平台 ' + (d.publish_summary.reached || 0) + '/' + d.publish_summary.total));
                }
                row.appendChild(el('span', 'tm-muted', fmtTimeShort(d.created_time)));
                const open = el('a', 'tm-btn sm', '打开');
                let outHref = '/agent/frontend/team?view=deliverables&dlv=' + encodeURIComponent(d.deliverable_id);
                const pierce = new URLSearchParams(window.location.search).get('w_fpc_pierce');
                if (pierce) outHref += '&w_fpc_pierce=' + encodeURIComponent(pierce);
                open.href = outHref;
                open.title = '直达产出并展开';
                row.appendChild(open);
                outBody.appendChild(row);
            });
        }
        outBox.appendChild(outBody);
        grid.appendChild(outBox);
        body.appendChild(grid);
        card.appendChild(body);
        td.appendChild(card);
        if (focusOutputs && deliverables.length) {
            setTimeout(function () {
                const first = outBody.querySelector('a');
                if (first) first.focus();
            }, 30);
        }
    };

    const DLV_STATUS_ACTIONS = {
        draft: [['review', '提交审核'], ['archived', '归档']],
        review: [['approved', '通过'], ['draft', '退回草稿'], ['archived', '归档']],
        approved: [['published', '发布'], ['archived', '归档']],
        published: [['archived', '归档']],
        archived: [],
    };

    TeamApp.prototype.loadDeliverables = function () {
        const self = this;
        const tbody = this.root.querySelector('#dlvRows');
        const msg = this.root.querySelector('#dlvMsg');
        const detail = this.root.querySelector('#dlvDetail');
        const projSel = this.root.querySelector('#dlvProject');
        detail.hidden = true;
        this.ensureProjects().then(function (projects) {
            // 项目下拉只填充一次
            if (projSel && !projSel.dataset.filled) {
                projSel.dataset.filled = '1';
                const ph = el('option', '', '全部项目');
                ph.value = '';
                projSel.appendChild(ph);
                projects.forEach(function (p) {
                    const o = el('option', '', p.name || p.project_key || ('#' + p.project_id));
                    o.value = p.project_id;
                    projSel.appendChild(o);
                });
            }
            const pid = parseInt(projSel ? projSel.value : '0', 10) || 0;
            // 未选项目 = 全部项目聚合视图（默认）——产出页打开就该看见产出，
            // 不能再给用户「请选择项目」的空表死胡同
            const status = self.root.querySelector('#dlvStatus') ? self.root.querySelector('#dlvStatus').value : '';
            const q = self.root.querySelector('#dlvQ') ? self.root.querySelector('#dlvQ').value.trim() : '';
            const sessionId = self.root.querySelector('#dlvSession') ? parseInt(self.root.querySelector('#dlvSession').value || '0', 10) || 0 : 0;
            msg.textContent = self.t('loading', '加载中…');
            tbody.innerHTML = '';
            self._dlvRowEls = {};
            self._dlvExpand = null;
            apiGet(self.deliverableApi + '/list?project_id=' + pid + '&status=' + encodeURIComponent(status) + '&q=' + encodeURIComponent(q) + '&session_id=' + sessionId).then(function (res) {
                msg.textContent = '';
                if (!res || !res.success) {
                    msg.textContent = self.t('loadFailed', '加载失败：') + ((res && res.msg) || '');
                    msg.className = 'tm-msg err';
                    return;
                }
                const list = (res.data && res.data.list) || [];
                self._dlvRows = {};
                if (!list.length) {
                    const tr = el('tr');
                    const td = el('td', 'tm-empty');
                    td.appendChild(el('div', '', self.t('noData', '暂无数据')));
                    td.appendChild(el('div', 'tm-empty-hint', self.t('noDlvHint', '智能体产出的文件、链接、摘要会登记在这里——先在流程页运行一个流程试试')));
                    td.colSpan = 9;
                    tr.appendChild(td);
                    tbody.appendChild(tr);
                    return;
                }
                // 项目 id→名映射（全项目聚合视图下的归属列）
                const projMap = {};
                (projects || []).forEach(function (p) { projMap[p.project_id] = p.name || ('#' + p.project_id); });
                list.forEach(function (d) {
                    self._dlvRows[d.deliverable_id] = d;
                    const tr = el('tr', 'clickable dlv-row');
                    tr.appendChild(el('td', 'tm-mono', d.deliverable_id));
                    const nameTd = el('td', 'tm-cell-ellipsis', d.name || '—');
                    nameTd.title = d.name || '';
                    tr.appendChild(nameTd);
                    const pid = parseInt(d.project_id, 10) || 0;
                    const projTd = el('td', 'tm-mono tm-cell-ellipsis-sm', pid ? ('📁 ' + (projMap[pid] || ('#' + pid))) : '🏢 组织级');
                    projTd.title = pid ? (projMap[pid] || ('#' + pid)) : '组织级';
                    tr.appendChild(projTd);
                    // BUG-137（2026-11-30 R61）同族歼灭：类型列 report/document 裸英文 token
                    // 与来源列 session:/node: 机器串 → 中文映射（值域实证：document/report/artifact/data/code；
                    // session/node/manual/task），未映射新类型退化原值可见不吞错。
                    const DLV_TYPE_TXT = {
                        document: self.t('dlvTypeDocument', '文档'),
                        report: self.t('dlvTypeReport', '报告'),
                        artifact: self.t('dlvTypeArtifact', '产物'),
                        data: self.t('dlvTypeData', '数据'),
                        code: self.t('dlvTypeCode', '代码')
                    };
                    const REF_TYPE_TXT = {
                        session: self.t('refSession', '会话'),
                        node: self.t('refNode', '节点'),
                        manual: self.t('refManual', '手工'),
                        task: self.t('refTask', '任务')
                    };
                    tr.appendChild(el('td', '', DLV_TYPE_TXT[d.type] || d.type || '—'));
                    const stTd = el('td');
                    stTd.appendChild(statusBadge(effectiveDeliverableStatus(d)));
                    if (window.AgentDeliverableUI && window.AgentDeliverableUI.tagWrap) {
                        const tagWrap = window.AgentDeliverableUI.tagWrap(d);
                        if (tagWrap) { tagWrap.style.marginLeft = '6px'; stTd.appendChild(tagWrap); }
                    }
                    tr.appendChild(stTd);
                    const refTypeTxt = REF_TYPE_TXT[d.ref_type] || d.ref_type || '';
                    tr.appendChild(el('td', 'tm-mono tm-nowrap', refTypeTxt + (d.ref_id ? ':' + d.ref_id : '')));
                    const sessTd = el('td', 'tm-mono');
                    if (parseInt(d.session_id || 0, 10) > 0) {
                        const link = el('a', 'tm-badge info', '💬#' + d.session_id);
                        link.href = (self.chatUrl || '/agent/frontend/chat') + '?session=' + encodeURIComponent(d.session_id);
                        link.title = d.session_title || ('会话 #' + d.session_id);
                        link.addEventListener('click', function (ev) { ev.stopPropagation(); });
                        sessTd.appendChild(link);
                    } else {
                        sessTd.textContent = '—';
                    }
                    tr.appendChild(sessTd);
                    tr.appendChild(el('td', 'tm-mono tm-nowrap', fmtTimeShort(d.created_time)));
                    const opsTd = el('td');
                    opsTd.appendChild(el('span', 'tm-hint', '▸'));
                    tr.appendChild(opsTd);
                    tr.addEventListener('click', function () { self.toggleDlvExpand(d, tr); });
                    self._dlvRowEls[d.deliverable_id] = tr;
                    tbody.appendChild(tr);
                });
                // 深联（?dlv=N）：列表就绪后自动展开目标产出物（行内手风琴，不再滚到底部面板）
                if (self._pendingDlvId) {
                    const target = self._dlvRows[self._pendingDlvId];
                    const rowEl = self._dlvRowEls[self._pendingDlvId];
                    self._pendingDlvId = 0;
                    if (target && rowEl) {
                        self.toggleDlvExpand(target, rowEl);
                    } else {
                        msg.textContent = '深链产出物不在当前筛选结果中——调整项目/状态过滤';
                        msg.className = 'tm-msg warn';
                    }
                }
            }).catch(function (e) {
                msg.textContent = self.t('loadFailed', '加载失败：') + (e && e.message ? e.message : e);
                msg.className = 'tm-msg err';
            });
        }).catch(function (e) {
            msg.textContent = self.t('loadFailed', '加载失败：') + (e && e.message ? e.message : e);
            msg.className = 'tm-msg err';
        });
    };

    /* 行内手风琴：点行 → 拉全量详情 → 在该行下方插展开卡（格式预览/操作/会话标记），
       不再滚到页面底部面板。再次点同一行或点其他行自动收起。 */
    TeamApp.prototype.toggleDlvExpand = function (d, tr) {
        const self = this;
        if (this._dlvExpand && this._dlvExpand.id === d.deliverable_id) {
            this.collapseDlvExpand();
            return;
        }
        this.collapseDlvExpand();
        const expTr = el('tr', 'dlv-expand-row');
        const td = el('td');
        td.colSpan = 9;
        td.appendChild(el('div', 'tm-empty', '加载详情…'));
        expTr.appendChild(td);
        tr.parentNode.insertBefore(expTr, tr.nextSibling);
        tr.classList.add('dlv-row-open');
        this._dlvExpand = { id: d.deliverable_id, tr: tr, expTr: expTr };
        apiGet(this.deliverableApi + '/detail?id=' + encodeURIComponent(d.deliverable_id)).then(function (res) {
            if (!self._dlvExpand || self._dlvExpand.id !== d.deliverable_id) return;
            const full = (res && res.success && res.data) ? res.data : d;
            self.renderDlvExpand(full, expTr);
        }).catch(function () {
            if (self._dlvExpand && self._dlvExpand.id === d.deliverable_id) self.renderDlvExpand(d, expTr);
        });
    };

    TeamApp.prototype.collapseDlvExpand = function () {
        if (!this._dlvExpand) return;
        if (this._dlvExpand.expTr && this._dlvExpand.expTr.parentNode) {
            this._dlvExpand.expTr.parentNode.removeChild(this._dlvExpand.expTr);
        }
        if (this._dlvExpand.tr) this._dlvExpand.tr.classList.remove('dlv-row-open');
        this._dlvExpand = null;
    };

    TeamApp.prototype.renderDlvExpand = function (d, expTr) {
        const self = this;
        const td = expTr.querySelector('td');
        td.innerHTML = '';
        const card = el('div', 'tm-card dlv-expand-card');
        const head = el('div', 'tm-card-h');
        head.appendChild(el('span', '', '交付物 #' + d.deliverable_id + ' · ' + (d.name || '')));
        // 会话标记：来源会话一键跳转
        if (window.AgentDeliverableUI) {
            const chip = window.AgentDeliverableUI.sessionChip(d);
            if (chip) head.appendChild(chip);
        }
        const closeBtn = el('button', 'tm-btn sm', '收起');
        closeBtn.type = 'button';
        closeBtn.addEventListener('click', function () { self.collapseDlvExpand(); });
        head.appendChild(closeBtn);
        card.appendChild(head);
        const body = el('div', 'tm-card-b');

        const meta = el('div');
        meta.style.cssText = 'display:flex;flex-wrap:wrap;gap:8px 20px;margin-bottom:10px;font-size:13px';
        function metaItem(label, value) {
            const s = el('span');
            s.appendChild(el('b', '', label + '：'));
            s.appendChild(document.createTextNode(value));
            return s;
        }
        meta.appendChild(metaItem('类型', d.type || '—'));
        meta.appendChild(metaItem('状态', ''));
        meta.lastChild.appendChild(statusBadge(effectiveDeliverableStatus(d)));

        // R271/R272：平台定向加发（标签点击→重新派单，目标收敛该平台）。
        // 发布状态机（dispatched/running/published/failed）在标签下方独立呈现，
        // 用户@后随时可见「在不在发、成没成功」。
        const republishToPlatform = function (platform) {
            apiPost(self.deliverableApi + '/publish', {
                deliverable_id: d.deliverable_id,
                platform: platform,
                instruction: '把产物发布到「' + platform + '」平台',
            }).then(function (res) {
                if (res && res.success) {
                    notify('已派单定向发布到「' + platform + '」（完成后该平台标签会更新）', 'success');
                    self._pendingDlvId = d.deliverable_id;
                    self.loadDeliverables();
                } else {
                    notify((res && res.msg) || '平台定向发布派单失败');
                }
            }).catch(function () {
                notify('平台定向发布派单失败：网络错误');
            });
        };
        if (window.AgentDeliverableUI && window.AgentDeliverableUI.tagChips) {
            const tagItem = metaItem('标签', '');
            window.AgentDeliverableUI.tagChips(d, {
                onPlatformTag: function (tag, platform) { republishToPlatform(platform); },
            }).forEach(function (chip) { tagItem.appendChild(chip); });
            meta.appendChild(tagItem);
        }
        // 发布状态机条：非 idle 才显示
        const pubState = String(d.publish_state || 'idle');
        if (pubState !== 'idle') {
            const PUB_STATE_TXT = {
                dispatched: ['info', '⚙️ 发布中（已派单，排队执行）'],
                running: ['run', '⚙️ 发布中，发布者正在执行'],
                published: ['ok', '✅ 发布成功'],
                failed: ['err', '❌ 发布失败'],
            };
            const ps = PUB_STATE_TXT[pubState] || ['info', pubState];
            const psItem = metaItem('发布', '');
            const psBadge = el('span', 'tm-badge ' + ps[0], ps[1]);
            psItem.appendChild(psBadge);
            // R275 核验徽标：任务走完 ≠ 真上线——服务端 URL 探测结论独立展示
            const VERIFY_TXT = {
                confirmed: ['ok', '✔ 已核验·真可访问'],
                blocked: ['info', '◌ 平台拦爬虫·未定论'],
                failed: ['err', '✘ 核验失败·不可访问'],
                unverified: ['run', '？无回执证据·待核实'],
            };
            const vState = String(d.publish_verify || 'none');
            if (pubState === 'published' && VERIFY_TXT[vState]) {
                const vb = el('span', 'tm-badge ' + VERIFY_TXT[vState][0], VERIFY_TXT[vState][1]);
                vb.style.marginLeft = '6px';
                if (d.publish_verify_note) vb.title = String(d.publish_verify_note);
                psItem.appendChild(vb);
            }
            if (d.publish_note) {
                const note = el('span', 'tm-hint', String(d.publish_note).slice(0, 120));
                note.style.cssText = 'font-size:12px;margin-left:6px;max-width:420px;display:inline-block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;vertical-align:middle';
                note.title = String(d.publish_note);
                psItem.appendChild(note);
            }
            if (parseInt(d.publish_task_id || 0, 10) > 0) {
                const tid = el('span', 'tm-mono tm-hint', '任务#' + d.publish_task_id);
                tid.style.cssText = 'font-size:11px;margin-left:4px;opacity:.7';
                psItem.appendChild(tid);
            }
            meta.appendChild(psItem);
        }
        meta.appendChild(metaItem('版本', /^v/i.test(String(d.version || '')) ? String(d.version) : 'v' + (d.version || '1')));
        meta.appendChild(metaItem('来源', (d.ref_type || '') + (d.ref_id ? ' · ' + d.ref_id : '')));
        meta.appendChild(metaItem('创建', fmtTimeShort(d.created_time)));
        meta.appendChild(metaItem('更新', fmtTime(d.updated_time)));
        if (d.url) {
            const a = el('a', 'tm-btn sm', '打开链接');
            a.href = d.url;
            a.target = '_blank';
            a.rel = 'noopener';
            meta.appendChild(a);
        }
        if (d.path) meta.appendChild(metaItem('路径', d.path));
        body.appendChild(meta);

        const actions = DLV_STATUS_ACTIONS[d.status] || [];
        if (d.status !== 'published' && d.status !== 'archived') {
            const pubBar = el('div');
            pubBar.style.cssText = 'display:flex;gap:8px;margin-bottom:10px;flex-wrap:wrap';
            // R269：未发布产物一键「发布上线」——@ 派单给来源智能体真实发布，
            // 拿到线上链接后由角色回写 published（与本地状态翻转不同，这是真发布）。
            const pub = el('button', 'tm-btn sm', '🚀 发布上线（派单发布）');
            pub.type = 'button';
            pub.title = '派单给产物来源智能体，把产物真实发布到线上';
            pub.addEventListener('click', function () {
                pub.disabled = true;
                const orig = pub.textContent;
                pub.textContent = '派单中…';
                apiPost(self.deliverableApi + '/publish', { deliverable_id: d.deliverable_id }).then(function (res) {
                    if (res && res.success) {
                        notify((res.msg || '已派单发布') + '（完成后产物状态会更新为已发布）', 'success');
                        self._pendingDlvId = d.deliverable_id;
                        self.loadDeliverables();
                    } else {
                        pub.disabled = false;
                        pub.textContent = orig;
                        notify((res && res.msg) || '发布派单失败');
                    }
                }).catch(function () {
                    pub.disabled = false;
                    pub.textContent = orig;
                    notify('发布派单失败：网络错误');
                });
            });
            pubBar.appendChild(pub);
            body.appendChild(pubBar);
        }
        if (actions.length) {
            const bar = el('div');
            bar.style.cssText = 'display:flex;gap:8px;margin-bottom:10px';
            actions.forEach(function (pair) {
                const b = el('button', 'tm-btn sm', pair[1]);
                b.type = 'button';
                b.addEventListener('click', function () {
                    apiPost(self.deliverableApi + '/status', { deliverable_id: d.deliverable_id, status: pair[0] }).then(function (res) {
                        if (res && res.success) {
                            d.status = pair[0];
                            // BUG-39：①状态迁移零 toast——用户点了「提交审核/通过/发布」毫无回执；
                            // ②loadDeliverables 全量重渲染销毁展开详情面板——用户被迫重新点开。
                            // toast 回执 + 复用 _pendingDlvId 深链机制保持展开
                            var doneLabel = { review: '已提交审核', approved: '已通过审核', published: '已发布', draft: '已退回草稿', archived: '已归档' }[pair[0]] || '状态已更新';
                            notify(doneLabel + ' #' + d.deliverable_id, 'success');
                            self._pendingDlvId = d.deliverable_id;
                            self.loadDeliverables();
                        } else {
                            const msg = self.root.querySelector('#dlvMsg');
                            if (msg) { msg.textContent = (res && res.msg) || '更新失败'; msg.className = 'tm-msg err'; }
                        }
                    });
                });
                bar.appendChild(b);
            });
            body.appendChild(bar);
        }

        // 下载 + @ 提示
        const dlBar = el('div');
        dlBar.style.cssText = 'display:flex;gap:8px;margin-bottom:10px;align-items:center';
        const canDownload = !!(d.content && String(d.content).trim()) || !!(d.path && String(d.path).trim());
        if (canDownload) {
            const dl = el('a', 'tm-btn sm', '⬇ 下载');
            dl.href = self.deliverableApi + '/download?id=' + encodeURIComponent(d.deliverable_id);
            dl.setAttribute('download', '');
            dlBar.appendChild(dl);
        }
        const atHint = el('span', 'tm-hint', '在聊天输入框 @ 可引用本产出物作为上下文');
        atHint.style.cssText = 'font-size:12px;color:var(--tm-text-3,#8a8f98)';
        dlBar.appendChild(atHint);
        body.appendChild(dlBar);

        // 格式识别预览（图片/音视频/PDF/HTML/md/json/代码…）
        if (window.AgentDeliverableUI) {
            body.appendChild(window.AgentDeliverableUI.previewEl(d, {
                mdFn: function (box, text) { renderMarkdown(text, box); },
            }));
        } else if (d.content) {
            const mdBox = el('div', 'tm-md-preview');
            mdBox.style.cssText = 'background:var(--tm-bg,#f6f7f9);border:1px solid var(--tm-line,#e5e7eb);border-radius:8px;padding:14px 16px;font-size:13px;max-height:520px;overflow:auto;line-height:1.65';
            renderMarkdown(d.content, mdBox);
            body.appendChild(mdBox);
        } else {
            body.appendChild(el('div', 'tm-empty', '（无正文内容）'));
        }
        card.appendChild(body);
        td.appendChild(card);
    };

    /* ================= 资料管理（组织级/项目级，引用只读） ================= */

    TeamApp.prototype.loadMaterials = function () {
        const self = this;
        const rowsEl = this.root.querySelector('#matRows');
        const msg = this.root.querySelector('#matMsg');
        if (!rowsEl) return;
        const projectSel = this.root.querySelector('#matProject');
        const fillProjects = function () {
            if (!projectSel || projectSel.dataset.filled) return Promise.resolve();
            return self.ensureProjects().then(function () {
                projectSel.dataset.filled = '1';
                projectSel.innerHTML = '';
                const all = el('option', '', '全部项目');
                all.value = '0';
                projectSel.appendChild(all);
                (self.projects || []).forEach(function (p) {
                    const opt = el('option', '', p.name || ('#' + p.project_id));
                    opt.value = String(p.project_id);
                    projectSel.appendChild(opt);
                });
            }).catch(function () {});
        };
        fillProjects().then(function () {
            const pid = projectSel ? parseInt(projectSel.value || '0', 10) || 0 : 0;
            const q = (self.root.querySelector('#matQ') || {}).value || '';
            rowsEl.innerHTML = '';
            rowsEl.appendChild(el('tr', '')).appendChild(el('td', 'tm-muted', self.t('loading', '加载中…')));
            apiGet(self.materialApi + '/list?project_id=' + pid + '&keyword=' + encodeURIComponent(q)).then(function (res) {
                rowsEl.innerHTML = '';
                if (!res || !res.success) throw new Error((res && res.msg) || 'list failed');
                const list = (res.data && res.data.list) || [];
                const scope = (self.root.querySelector('#matScope') || {}).value || 'project';
                const filtered = list.filter(function (m) {
                    return scope === 'org' ? parseInt(m.project_id, 10) === 0 : true;
                });
                if (!filtered.length) {
                    const tr = el('tr');
                    const td = el('td', 'tm-muted', '暂无资料。组织级资料在项目上下文中只读引用；项目资料只能由所属项目管理。');
                    td.colSpan = 8;
                    tr.appendChild(td);
                    rowsEl.appendChild(tr);
                }
                filtered.forEach(function (m) { rowsEl.appendChild(self.materialRow(m)); });
                if (msg) msg.textContent = '';
            }).catch(function (e) {
                rowsEl.innerHTML = '';
                if (msg) {
                    msg.textContent = self.t('loadFailed', '加载失败：') + (e && e.message ? e.message : e);
                    msg.className = 'tm-msg err';
                }
            });
        });
    };

    TeamApp.prototype.materialRow = function (m) {
        const self = this;
        const tr = el('tr');
        tr.appendChild(el('td', 'tm-mono', m.material_id));
        const scopeTd = el('td');
        scopeTd.appendChild(el('span', 'tm-badge ' + (parseInt(m.project_id, 10) === 0 ? 'info' : ''), m.scope_label || (parseInt(m.project_id, 10) === 0 ? '组织级' : '项目级')));
        tr.appendChild(scopeTd);
        tr.appendChild(el('td', 'tm-mono', m.material_key));
        tr.appendChild(el('td', '', m.title));
        tr.appendChild(el('td', '', m.type));
        tr.appendChild(el('td', 'tm-mono', m.path || m.url || '内嵌内容'));
        const mention = el('td', 'tm-mono', '@资料:' + m.material_key);
        tr.appendChild(mention);
        const ops = el('td');
        ops.style.whiteSpace = 'nowrap';
        const view = el('button', 'tm-btn sm', '查看');
        view.type = 'button';
        view.addEventListener('click', function () { self.openMaterialViewer(m); });
        ops.appendChild(view);
        const readonly = parseInt(m.project_id, 10) === 0 && ((self.root.querySelector('#matScope') || {}).value || 'project') === 'project';
        if (readonly) {
            ops.appendChild(el('span', 'tm-badge warn', '只读引用'));
        } else {
            const edit = el('button', 'tm-btn sm', '编辑');
            edit.type = 'button';
            edit.addEventListener('click', function () { self.openMaterialEditor(m); });
            ops.appendChild(edit);
            const del = el('button', 'tm-btn sm danger', '删除');
            del.type = 'button';
            del.addEventListener('click', function () { self.deleteMaterial(m); });
            ops.appendChild(del);
        }
        tr.appendChild(ops);
        return tr;
    };

    /* 轻量确认弹层：替代原生 confirm（BUG-03 统一提示范式） */
    TeamApp.prototype.confirmDialog = function (message, onOk) {
        const old = document.getElementById('tmConfirmModal');
        if (old) old.remove();
        const overlay = el('div', 'tm-modal-overlay');
        overlay.id = 'tmConfirmModal';
        const box = el('div', 'tm-modal');
        box.style.maxWidth = '380px';
        box.appendChild(el('div', 'tm-modal-title', this.t('confirm', '确认操作')));
        const body = el('div', 'tm-hint');
        body.style.whiteSpace = 'pre-wrap';
        body.style.fontSize = '13px';
        body.style.color = 'var(--tm-text)';
        body.textContent = message;
        box.appendChild(body);
        const foot = el('div', 'tm-modal-foot');
        const cancelBtn = el('button', 'tm-btn', this.t('cancel', '取消'));
        const okBtn = el('button', 'tm-btn primary', this.t('confirmOk', '确定'));
        foot.appendChild(cancelBtn); foot.appendChild(okBtn); box.appendChild(foot);
        overlay.appendChild(box); document.body.appendChild(overlay);
        const close = function () { overlay.remove(); };
        cancelBtn.addEventListener('click', close);
        overlay.addEventListener('click', function (e) { if (e.target === overlay) close(); });
        okBtn.addEventListener('click', function () { close(); onOk(); });
    };

    TeamApp.prototype.openMaterialViewer = function (m) {
        const old = document.getElementById('tmMaterialModal');
        if (old) old.remove();
        const overlay = el('div', 'tm-modal-overlay');
        overlay.id = 'tmMaterialModal';
        const box = el('div', 'tm-modal');
        const readonly = parseInt(m.project_id, 10) === 0 && ((this.root.querySelector('#matScope') || {}).value || 'project') === 'project';
        box.appendChild(el('div', 'tm-modal-title', '查看资料' + (readonly ? '（组织级·项目上下文只读）' : '')));
        const meta = el('div', 'tm-hint');
        meta.textContent = 'id=' + m.material_id + ' · key=' + m.material_key + ' · 类型=' + (m.type || 'text') + ' · 引用格式=@资料:' + m.material_key;
        box.appendChild(meta);
        const rows = [
            ['标题', m.title || ''],
            ['文件位置', m.path || ''],
            ['链接 URL', m.url || ''],
        ];
        rows.forEach(function (r) {
            if (!r[1]) return;
            const f = el('div', 'tm-field');
            f.appendChild(el('span', 'tm-field-label', r[0]));
            f.appendChild(el('div', 'tm-mono', r[1]));
            box.appendChild(f);
        });
        const body = el('div', 'tm-field');
        body.appendChild(el('span', 'tm-field-label', '正文/摘要'));
        const pre = document.createElement('pre');
        pre.className = 'tm-input';
        pre.style.whiteSpace = 'pre-wrap';
        pre.style.maxHeight = '320px';
        pre.style.overflow = 'auto';
        pre.textContent = m.content ? String(m.content) : '（无内嵌正文；file/link 资料运行时按位置/链接只读引用）';
        body.appendChild(pre);
        box.appendChild(body);
        const foot = el('div', 'tm-modal-foot');
        const copy = el('button', 'tm-btn', '复制引用');
        const closeBtn = el('button', 'tm-btn primary', '关闭');
        foot.appendChild(copy); foot.appendChild(closeBtn); box.appendChild(foot); overlay.appendChild(box); document.body.appendChild(overlay);
        const close = function () { overlay.remove(); };
        closeBtn.addEventListener('click', close);
        overlay.addEventListener('click', function (e) { if (e.target === overlay) close(); });
        copy.addEventListener('click', function () {
            const txt = '@资料:' + m.material_key;
            if (navigator.clipboard) navigator.clipboard.writeText(txt);
            copy.textContent = '已复制';
            setTimeout(function(){ copy.textContent = '复制引用'; }, 900);
        });
    };

    TeamApp.prototype.openMaterialEditor = function (m) {
        const self = this;
        const old = document.getElementById('tmMaterialModal');
        if (old) old.remove();
        const scope = (this.root.querySelector('#matScope') || {}).value || 'project';
        const projectSel = this.root.querySelector('#matProject');
        const pid = projectSel ? parseInt(projectSel.value || '0', 10) || 0 : 0;
        const isEdit = !!(m && m.material_id);
        const overlay = el('div', 'tm-modal-overlay');
        overlay.id = 'tmMaterialModal';
        const box = el('div', 'tm-modal');
        box.appendChild(el('div', 'tm-modal-title', (isEdit ? '编辑资料' : '登记资料') + (scope === 'org' ? '（组织级）' : '（项目级）')));
        const grid = el('div', 'tm-form-grid');
        const mkInput = function (label, value, ph) {
            const f = el('label', 'tm-field');
            f.appendChild(el('span', 'tm-field-label', label));
            const i = document.createElement('input');
            i.className = 'tm-input';
            i.value = value || '';
            if (ph) i.placeholder = ph;
            f.appendChild(i);
            grid.appendChild(f);
            return i;
        };
        const keyI = mkInput('资料 key（@资料引用用）', m && m.material_key, 'hanfu_ops_sop');
        if (isEdit) keyI.disabled = true;
        const titleI = mkInput('标题', m && m.title);
        const typeI = mkInput('类型 text/file/link/data', m && m.type || 'text');
        const pathI = mkInput('文件位置（外部文件只读授权）', m && m.path, '/绝对/路径/sop.md');
        const urlI = mkInput('链接 URL', m && m.url, 'https://…');
        box.appendChild(grid);
        const ta = document.createElement('textarea');
        ta.className = 'tm-input';
        ta.rows = 7;
        ta.placeholder = '资料正文/摘要；运行时注入节点。文件资料可只填摘要+位置。';
        ta.value = m && m.content ? String(m.content) : '';
        const tf = el('label', 'tm-field');
        tf.appendChild(el('span', 'tm-field-label', '正文/摘要'));
        tf.appendChild(ta);
        box.appendChild(tf);
        const hint = el('div', 'tm-hint', '权限：组织级资料只有组织管理可改；项目上下文引用为只读。项目资料只归所属项目管理。');
        box.appendChild(hint);
        const err = el('div', 'tm-msg err');
        err.style.display = 'none';
        box.appendChild(err);
        const foot = el('div', 'tm-modal-foot');
        const cancel = el('button', 'tm-btn', '取消');
        const save = el('button', 'tm-btn primary', '保存');
        foot.appendChild(cancel); foot.appendChild(save); box.appendChild(foot); overlay.appendChild(box); document.body.appendChild(overlay);
        const close = function () { overlay.remove(); };
        cancel.addEventListener('click', close);
        overlay.addEventListener('click', function (e) { if (e.target === overlay) close(); });
        save.addEventListener('click', function () {
            const payload = {
                material_id: isEdit ? m.material_id : 0,
                project_id: scope === 'org' ? 0 : (isEdit ? m.project_id : pid),
                actor_project_id: scope === 'org' ? 0 : (isEdit ? (parseInt(m.project_id, 10) || pid) : pid),
                manage_scope: scope,
                material_key: keyI.value.trim(),
                title: titleI.value.trim(),
                type: typeI.value.trim() || 'text',
                path: pathI.value.trim(),
                url: urlI.value.trim(),
                content: ta.value,
            };
            if (!payload.title) { err.textContent = '标题必填'; err.style.display = ''; return; }
            if (!isEdit && payload.project_id <= 0 && scope !== 'org') {
                err.textContent = '请先选择具体项目再登记项目资料；组织级资料请切换「组织级资料」。'; err.style.display = ''; return;
            }
            save.disabled = true;
            apiPost(self.materialApi + '/save', payload).then(function (res) {
                save.disabled = false;
                if (res && res.success) {
                    close();
                    // BUG-40：保存成功显式 toast（与删除链同口径）
                    notify('资料「' + payload.title + '」' + (isEdit ? '已保存' : '已登记'), 'success');
                    self.loadMaterials();
                }
                else { err.textContent = (res && res.msg) || '保存失败'; err.style.display = ''; }
            }).catch(function (e2) {
                save.disabled = false; err.textContent = '保存失败：' + (e2 && e2.message ? e2.message : e2); err.style.display = '';
            });
        });
    };

    TeamApp.prototype.deleteMaterial = function (m) {
        const self = this;
        this.confirmDialog('确定删除资料「' + (m.title || m.material_key) + '」？', function () {
            const scope = parseInt(m.project_id, 10) === 0 ? 'org' : 'project';
            apiPost(self.materialApi + '/delete', {
                material_id: m.material_id,
                manage_scope: scope,
                actor_project_id: scope === 'org' ? 0 : parseInt(m.project_id, 10) || 0,
            }).then(function (res) {
                if (res && res.success) { notify('已删除', 'success'); self.loadMaterials(); }
                else notify((res && res.msg) || '删除失败');
            });
        });
    };

    /* ================= 角色管理（双轨：全局 + 项目私有） ================= */

    TeamApp.prototype.loadRoles = function (force) {
        const self = this;
        const listEl = this.root.querySelector('#roleList');
        const msg = this.root.querySelector('#roleMsg');
        if (!listEl) return;
        if (msg) { msg.textContent = this.t('loading', '加载中…'); msg.className = 'tm-msg'; }
        const filter = this.root.querySelector('#roleProjectFilter');
        const fillFilter = function () {
            if (!filter || filter.dataset.filled) return;
            filter.dataset.filled = '1';
            (self.roleMeta && self.roleMeta.projects || []).forEach(function (p) {
                const opt = el('option', '', p.name);
                opt.value = String(p.project_id);
                filter.appendChild(opt);
            });
        };
        Promise.all([
            apiGet(this.roleApi + '/list'),
            this.roleMeta ? Promise.resolve({ success: true, data: this.roleMeta }) : apiGet(this.roleApi + '/form-meta'),
            apiGet(this.roleApi + '/agents'),
        ]).then(function (results) {
            const listRes = results[0];
            const metaRes = results[1];
            const agentsRes = results[2];
            if (!listRes || !listRes.success) throw new Error((listRes && listRes.msg) || 'list failed');
            self.mgmtRoles = (listRes.data && listRes.data.roles) || [];
            if (metaRes && metaRes.success) self.roleMeta = metaRes.data || {};
            self.roleAgents = (agentsRes && agentsRes.data && agentsRes.data.agents) || [];
            fillFilter();
            self.renderRoles();
            if (msg) msg.textContent = '';
        }).catch(function (e) {
            if (msg) {
                msg.textContent = self.t('loadFailed', '加载失败：') + (e && e.message ? e.message : e);
                msg.className = 'tm-msg err';
            }
        });
    };

    TeamApp.prototype.projectLabel = function (pid) {
        if (!pid) return '全局';
        const p = (this.projectMap || {})[pid] || ((this.roleMeta && this.roleMeta.projects || []).find(function (x) { return x.project_id === pid; }));
        return p ? p.name : ('#' + pid);
    };

    TeamApp.prototype.renderRoles = function () {
        const self = this;
        const listEl = this.root.querySelector('#roleList');
        if (!listEl) return;
        const filter = this.root.querySelector('#roleProjectFilter');
        const fpid = filter ? filter.value : '';
        let roles = this.mgmtRoles.slice();
        if (fpid !== '') roles = roles.filter(function (r) { return String(r.project_id || 0) === fpid; });
        // 组织树排序：parent 在前
        const byId = {};
        roles.forEach(function (r) { byId[r.role_id] = r; });
        const childrenOf = {};
        const roots = [];
        roles.forEach(function (r) {
            const pid = r.parent_role_id || 0;
            if (pid && byId[pid]) {
                (childrenOf[pid] = childrenOf[pid] || []).push(r);
            } else {
                roots.push(r);
            }
        });
        const groups = {};
        roots.sort(function (a, b) { return (parseInt(b.is_default, 10) - parseInt(a.is_default, 10)) || (a.role_id - b.role_id); });
        const ordered = [];
        const walk = function (r, depth) {
            ordered.push({ role: r, depth: depth });
            (childrenOf[r.role_id] || []).forEach(function (c) { walk(c, depth + 1); });
        };
        roots.forEach(function (r) { walk(r, 0); });
        // 按组织分组展示（2026-12-04 用户裁决）：pid=0 再拆「系统」（is_system=1，
        // 平台控制平面固定件）与「全局」（用户自建全局角色），项目角色归各项目组。
        const groupOrder = [];
        const groupMap = {};
        const groupKeyOf = function (r) {
            const pid = parseInt(r.project_id, 10) || 0;
            if (pid > 0) return 'p' + pid;
            return parseInt(r.is_system, 10) === 1 ? 'sys' : 'global';
        };
        ordered.forEach(function (item) {
            const gk = groupKeyOf(item.role);
            if (!groupMap[gk]) { groupMap[gk] = []; groupOrder.push(gk); }
            groupMap[gk].push(item);
        });
        const groupRank = function (gk) { return gk === 'sys' ? 0 : (gk === 'global' ? 1 : 2); };
        groupOrder.sort(function (a, b) {
            return (groupRank(a) - groupRank(b)) || (String(a) < String(b) ? -1 : 1);
        });
        const groupLabel = function (gk) {
            if (gk === 'sys') return '系统';
            if (gk === 'global') return '全局';
            return self.projectLabel(parseInt(gk.slice(1), 10) || 0);
        };

        listEl.innerHTML = '';
        if (!ordered.length) {
            listEl.appendChild(el('div', 'tm-msg', '暂无角色——点「＋ 新建角色」或让节点助手生成'));
            return;
        }
        groupOrder.forEach(function (gk) {
            const g = groupMap[gk];
            const wrap = el('div', 'tm-card');
            const head = el('div', 'tm-card-h', groupLabel(gk));
            head.appendChild(el('span', 'tm-badge info', String(g.length)));
            wrap.appendChild(head);
            const body = el('div');
            g.forEach(function (item) {
                const r = item.role;
                const node = el('div', 'tm-org-node');
                const row = el('div', 'tm-org-row');
                row.style.paddingLeft = (item.depth * 18) + 'px';
                row.appendChild(el('div', 'tm-org-ico', '👤'));
                const main = el('div', 'tm-org-main');
                const nameLine = el('div', 'tm-org-name');
                nameLine.appendChild(el('span', '', r.name || r.code));
                nameLine.appendChild(el('span', 'tm-org-code', r.code || ''));
                nameLine.appendChild(statusBadge(r.status === 'enabled' ? 'enabled' : 'disabled'));
                if (parseInt(r.is_system, 10) === 1) {
                    const sysB = el('span', 'tm-badge info', '系统');
                    sysB.title = '系统角色：平台控制平面固定件，不允许修改';
                    nameLine.appendChild(sysB);
                }
                if (parseInt(r.is_default, 10)) nameLine.appendChild(el('span', 'tm-badge info', '默认'));
                if (r.agent_code) nameLine.appendChild(el('span', 'tm-badge', r.agent_code));
                if (r.work_mode) {
                    const wB = el('span', 'tm-badge', self.modeLabelOf(r.work_mode));
                    wB.title = '工作模式（方法论）';
                    nameLine.appendChild(wB);
                }
                main.appendChild(nameLine);
                if (r.description) {
                    const d = el('div', 'tm-org-desc', r.description);
                    d.title = r.description;
                    main.appendChild(d);
                }
                row.appendChild(main);
                const ops = el('span', 'tm-role-ops');
                const mkBtn = function (label, fn, cls) {
                    const b = el('button', 'tm-btn sm' + (cls ? ' ' + cls : ''), label);
                    b.type = 'button';
                    b.addEventListener('click', function (e) { e.stopPropagation(); fn(); });
                    return b;
                };
                // 「＋下属」一键在节点下新增（2026-11-26 用户指定）：省去在长下拉里找上级，
                // 新建模态自动预选本角色为上级、并继承归属项目（下属通常同项目）。
                ops.appendChild(mkBtn('＋下属', function () {
                    self.openRoleEditor({ parent_role_id: r.role_id, project_id: r.project_id || 0 });
                }));
                // 系统角色锁定（2026-12-04 用户立法）：平台固定件隐藏编辑/停用/删除。
                if (parseInt(r.is_system, 10) !== 1) {
                    ops.appendChild(mkBtn('编辑', function () { self.openRoleEditor(r); }));
                    ops.appendChild(mkBtn(r.status === 'enabled' ? '停用' : '启用', function () { self.toggleRole(r); }));
                    ops.appendChild(mkBtn('删除', function () { self.deleteRole(r); }, 'danger'));
                }
                row.appendChild(ops);
                node.appendChild(row);
                body.appendChild(node);
            });
            wrap.appendChild(body);
            listEl.appendChild(wrap);
        });
    };

    TeamApp.prototype.ensureRoleMeta = function () {
        if (this.roleMeta) return Promise.resolve(this.roleMeta);
        return apiGet(this.roleApi + '/form-meta').then((res) => {
            if (res && res.success) this.roleMeta = res.data || {};
            return this.roleMeta || {};
        });
    };

    TeamApp.prototype.openRoleEditor = function (role) {
        const self = this;
        // BUG-165（2026-11-30 R79）：组织 tab 四件套直开编辑器时 mgmtRoles/roleAgents 均为空
        // （仅角色管理 tab loadRoles 填充）——父角色下拉只剩「（顶层）」一项，「＋下属」预选静默落空。
        // 三路并行预取：form-meta + org 角色（ensureRoles 幂等缓存）+ agents。
        const agentsPromise = (self.roleAgents && self.roleAgents.length)
            ? Promise.resolve(self.roleAgents)
            : apiGet(this.roleApi + '/agents').then(function (res) {
                self.roleAgents = (res && res.data && res.data.agents) || [];
                return self.roleAgents;
            }).catch(function () { return []; });
        // BUG-303（2026-12-02 R184）：编辑态必须以 role/detail 全量行为唯一数据源——
        // 组织树入口传入的是 org API 瘦身行（无 skills/permissions/plugins/system_prompt
        // 四字段），直接渲染会出现「技能 checkbox 全未勾」的假镜像，盲存一次即清空
        // 角色全部技能授权+权限+插件+人设（2026-11-26 权限清空同族但更致命）。
        const wantsEdit = !!(role && role.role_id);
        const detailPromise = wantsEdit
            ? apiGet(this.roleApi + '/detail?id=' + encodeURIComponent(role.role_id)).catch(function () { return null; })
            : Promise.resolve(null);
        Promise.all([this.ensureRoleMeta(), this.ensureRoles().catch(function () { return []; }), agentsPromise, detailPromise]).then(function (results) {
            const meta = self.roleMeta || {};
            // 编辑态：detail 成功则用全量行替换传入的（可能瘦身的）行；
            // detail 失败保留原行渲染但记录镜像不完整标记——保存时硬阻断（防盲存清库）。
            let detailBroken = false;
            if (wantsEdit) {
                const detailRes = results[3];
                const fullRole = detailRes && detailRes.success && detailRes.data && detailRes.data.role;
                if (fullRole && fullRole.role_id) {
                    role = fullRole;
                } else {
                    detailBroken = true;
                }
            }
            const isEdit = wantsEdit;
            const old = document.getElementById('tmRoleModal');
            if (old) old.remove();

            const overlay = el('div', 'tm-modal-overlay');
            overlay.id = 'tmRoleModal';
            const box = el('div', 'tm-modal');
            let modalTitle = isEdit ? '编辑角色' : '新建角色';
            if (!isEdit && role && role.parent_role_id) {
                const pn = self.roleName ? self.roleName(role.parent_role_id) : '';
                if (pn) modalTitle = '新建下属角色 · 上级：' + pn;
            }
            box.appendChild(el('div', 'tm-modal-title', modalTitle));

            const grid = el('div', 'tm-form-grid');
            const mkField = function (label, input) {
                const f = el('label', 'tm-field');
                f.appendChild(el('span', 'tm-field-label', label));
                f.appendChild(input);
                grid.appendChild(f);
                return input;
            };
            const inp = function (value, ph) {
                const i = document.createElement('input');
                i.className = 'tm-input';
                i.value = value || '';
                if (ph) i.placeholder = ph;
                return i;
            };
            const sel = function (options, value) {
                const s = document.createElement('select');
                s.className = 'tm-input';
                options.forEach(function (o) {
                    const opt = document.createElement('option');
                    opt.value = o.v; opt.textContent = o.t;
                    s.appendChild(opt);
                });
                // value=0 是合法选项（如归属「全局」project_id=0），不能用 || 兜底（falsy 吞 0）
                s.value = (value === null || value === undefined) ? '' : String(value);
                return s;
            };

            const fCode = mkField('代码 code', inp(role && role.code, '小写字母/数字/下划线'));
            const fName = mkField('名称', inp(role && role.name));
            const fDesc = mkField('描述', inp(role && role.description));
            const parentOpts = [{ v: '0', t: '（顶层）' }];
            // BUG-165：父角色候选源容错——mgmtRoles（角色管理 tab 列表）为空时回退
            // org 树角色（ensureRoles），两源 role_id/name/code 同构可互换；按 role_id 去重。
            const parentPool = (self.mgmtRoles && self.mgmtRoles.length) ? self.mgmtRoles : (self.roles || []);
            const seenParentIds = {};
            parentPool.forEach(function (r) {
                if (!r || !r.role_id || seenParentIds[r.role_id]) return;
                seenParentIds[r.role_id] = true;
                if (isEdit && r.role_id === role.role_id) return;
                parentOpts.push({ v: String(r.role_id), t: r.name + '（' + r.code + '）' });
            });
            const fParent = mkField('上级角色', sel(parentOpts, role && role.parent_role_id));
            const projOpts = [{ v: '0', t: '全局（各项目复用）' }];
            (meta.projects || []).forEach(function (p) { projOpts.push({ v: String(p.project_id), t: p.name }); });
            const fProject = mkField('归属', sel(projOpts, role && role.project_id));
            const agentOpts = [{ v: '', t: '通用（跟随引擎）' }];
            (self.roleAgents || []).forEach(function (a) { agentOpts.push({ v: a.code, t: a.name + '（' + a.code + '）' }); });
            const fAgent = mkField('智能体', sel(agentOpts, role && role.agent_code));
            const modelOpts = [{ v: '0', t: '（默认模型）' }];
            (meta.models || []).forEach(function (m) { modelOpts.push({ v: String(m.id), t: m.name + '（' + m.code + '）' }); });
            const fModel = mkField('模型', sel(modelOpts, role && role.model_id));
            const modeOpts = [{ v: '', t: '（默认）' }];
            (meta.work_modes || []).forEach(function (m) { if (m.enabled) modeOpts.push({ v: m.code, t: m.name }); });
            modeOpts.push({ v: 'ask', t: 'ask' }, { v: 'plan', t: 'plan' }, { v: 'code', t: 'code' });
            const fMode = mkField('工作模式', sel(modeOpts, role && role.work_mode));
            const tierOpts = [{ v: 'code', t: 'code' }, { v: 'plan', t: 'plan' }, { v: 'ask', t: 'ask' }];
            const fTier = mkField('执行档位', sel(tierOpts, role && role.exec_tier || 'code'));
            const fStatus = mkField('状态', sel([{ v: 'enabled', t: '启用' }, { v: 'disabled', t: '停用' }], role && role.status || 'enabled'));
            const fSelfOptimize = mkField('自优化学习', sel([{ v: '1', t: '开启（默认）' }, { v: '0', t: '关闭' }], role && typeof role.self_optimize_enabled !== 'undefined' ? role.self_optimize_enabled : 1));
            box.appendChild(grid);

            const lessons = role && Array.isArray(role.learning_notes) ? role.learning_notes : [];
            if (lessons.length) {
                const lessonBox = el('div', 'tm-field');
                lessonBox.appendChild(el('span', 'tm-field-label', '方法级经验教训（自学习累积）'));
                const ul = el('div', 'tm-hint');
                lessons.slice(-8).forEach(function (ln) {
                    ul.appendChild(el('div', '', '• ' + (ln.lesson || '')));
                });
                lessonBox.appendChild(ul);
                box.appendChild(lessonBox);
            }

            const ta = document.createElement('textarea');
            ta.className = 'tm-input';
            ta.rows = 4;
            ta.placeholder = '系统提示词：角色人设/职责/输出规范';
            ta.value = role && role.system_prompt ? String(role.system_prompt) : '';
            const pf = el('label', 'tm-field');
            pf.appendChild(el('span', 'tm-field-label', '系统提示词'));
            pf.appendChild(ta);
            box.appendChild(pf);

            // 技能多选
            const skWrap = el('div', 'tm-field');
            skWrap.appendChild(el('span', 'tm-field-label', '技能'));
            const skBox = el('div', 'tm-skill-box');
            const curSkills = role && Array.isArray(role.skills) ? role.skills : [];
            (meta.skills || []).forEach(function (s) {
                const lab = el('label', 'tm-skill-item');
                const cb = document.createElement('input');
                cb.type = 'checkbox';
                cb.value = s.code;
                cb.checked = curSkills.indexOf(s.code) >= 0;
                lab.appendChild(cb);
                lab.appendChild(el('span', '', s.name || s.code));
                skBox.appendChild(lab);
            });
            skWrap.appendChild(skBox);
            box.appendChild(skWrap);

            const err = el('div', 'tm-msg err');
            err.style.display = 'none';
            box.appendChild(err);

            const foot = el('div', 'tm-modal-foot');
            const cancel = el('button', 'tm-btn', '取消');
            cancel.type = 'button';
            const save = el('button', 'tm-btn primary', isEdit ? '保存' : '创建');
            save.type = 'button';
            foot.appendChild(cancel);
            foot.appendChild(save);
            box.appendChild(foot);
            overlay.appendChild(box);
            document.body.appendChild(overlay);

            // BUG-303：detail 镜像不完整时编辑器显示但保存硬阻断——
            // 镜像不完整的编辑=盲存清库的前奏（skills/permissions/plugins/system_prompt
            // 全会被空值覆写），宁可不让人存也不给数据破坏留门。
            if (detailBroken) {
                err.textContent = '角色详情加载失败，编辑镜像不完整——为防止清空技能/权限/提示词，本次编辑禁止保存。请关闭后重试。';
                err.style.display = '';
                save.disabled = true;
            }

            const close = function () { overlay.remove(); };
            overlay.addEventListener('click', function (e) { if (e.target === overlay) close(); });
            cancel.addEventListener('click', close);
            save.addEventListener('click', function () {
                if (detailBroken) return;
                const skills = [];
                skBox.querySelectorAll('input[type=checkbox]:checked').forEach(function (cb) { skills.push(cb.value); });
                const payload = {
                    role_id: isEdit ? role.role_id : 0,
                    code: fCode.value.trim(),
                    name: fName.value.trim(),
                    description: fDesc.value.trim(),
                    system_prompt: ta.value,
                    parent_role_id: parseInt(fParent.value, 10) || 0,
                    project_id: parseInt(fProject.value, 10) || 0,
                    agent_code: fAgent.value,
                    model_id: parseInt(fModel.value, 10) || 0,
                    work_mode: fMode.value,
                    exec_tier: fTier.value,
                    status: fStatus.value,
                    self_optimize_enabled: parseInt(fSelfOptimize.value, 10) ? 1 : 0,
                    skills: skills,
                    // 权限/插件回传原值（2026-11-26 数据破坏修复）：本编辑器未暴露这两项编辑，
                    // 硬编码空数组会在每次保存时清空角色权限——执行岗瞬间无牙。
                    // 编辑=原样回传保留；新建=空（由建团基线/role.manage 后续授予）
                    permissions: isEdit && Array.isArray(role.permissions) ? role.permissions : [],
                    plugins: isEdit && Array.isArray(role.plugins) ? role.plugins : [],
                };
                if (!payload.code || !payload.name) {
                    err.textContent = 'code 与 name 必填';
                    err.style.display = '';
                    return;
                }
                save.disabled = true;
                apiPost(self.roleApi + '/save', payload).then(function (res) {
                    save.disabled = false;
                    if (res && res.success) {
                        close();
                        // BUG-40：保存成功显式 toast（与删除/停用链同口径）
                        notify(isEdit ? '角色「' + payload.name + '」已保存' : '角色「' + payload.name + '」已创建', 'success');
                        self.refreshRolesAnywhere();
                    } else {
                        err.textContent = (res && res.msg) || '保存失败';
                        err.style.display = '';
                    }
                }).catch(function (e2) {
                    save.disabled = false;
                    err.textContent = '保存失败：' + (e2 && e2.message ? e2.message : e2);
                    err.style.display = '';
                });
            });
        });
    };

    // BUG-167（2026-11-30 R79）：角色写操作后的刷新必须视口感知——
    // 组织 tab 发起的启停/删除/保存若只 loadRoles，org 树陈旧不动（操作看似哑弹）。
    TeamApp.prototype.refreshRolesAnywhere = function () {
        if (this.currentView === 'org') {
            this.rolesLoaded = false;
            this.loadOrg();
        } else {
            this.loadRoles(true);
        }
    };

    TeamApp.prototype.toggleRole = function (role) {
        const self = this;
        apiPost(this.roleApi + '/toggle', { role_id: role.role_id }).then(function (res) {
            if (res && res.success) {
                // BUG-40：状态迁移显式 success toast——「已停用」命中警示态排除正则，自动判型不可信
                const st = res.data && res.data.status;
                notify('角色「' + (role.name || role.code) + '」' + (st === 'enabled' ? '已启用' : '已停用'), 'success');
                self.refreshRolesAnywhere();
            }
            else notify((res && res.msg) || '操作失败');
        });
    };

    TeamApp.prototype.deleteRole = function (role) {
        const self = this;
        this.confirmDialog('确定删除角色「' + (role.name || role.code) + '」？关联会话将失去角色绑定。', function () {
            apiPost(self.roleApi + '/delete', { role_id: role.role_id }).then(function (res) {
                if (res && res.success) { notify('已删除', 'success'); self.refreshRolesAnywhere(); }
                else notify((res && res.msg) || '删除失败');
            });
        });
    };

    window.AgentTeamModule = {
        mount: function (root) {
            if (!root || root.__agentTeamMounted) return;
            root.__agentTeamMounted = true;
            new TeamApp(root);
        },
    };

    function boot() {
        document.querySelectorAll('[data-weline-load~="agentTeam"]').forEach(function (el) {
            window.AgentTeamModule.mount(el);
        });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
