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
        }).then(function (r) { return r.json(); });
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
            enabled: ['ok', '启用'], disabled: ['err', '停用'],
            active: ['ok', '启用'], archived: ['warn', '归档'], draft: ['', '草稿'],
            queued: ['info', '排队'], running: ['info', '运行中'],
            awaiting_approval: ['warn', '待审批'], done: ['ok', '完成'],
            failed: ['err', '失败'], cancelled: ['warn', '已取消'],
            review: ['warn', '待审核'], approved: ['ok', '已通过'],
            published: ['ok', '已发布'],
        };
        const m = map[status] || ['', status || '—'];
        return el('span', 'tm-badge ' + m[0], m[1]);
    }

    const TASK_STATUS_TXT = {
        queued: '排队中', running: '运行中', awaiting_approval: '待审批',
        done: '已完成', failed: '失败', cancelled: '已取消',
    };

    function taskStatusBadge(status) {
        const cls = {
            queued: 'info', running: 'info', awaiting_approval: 'warn',
            done: 'ok', failed: 'err', cancelled: 'warn',
        }[status] || '';
        return el('span', 'tm-badge ' + cls, TASK_STATUS_TXT[status] || status || '—');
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
        this.showView('org');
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
        const refresh = this.root.querySelector('#tmRefresh');
        if (refresh) refresh.addEventListener('click', function () { self.refresh(); });

        const taskReload = this.root.querySelector('#taskReload');
        if (taskReload) taskReload.addEventListener('click', function () { self.loadTasks(); });
        const taskProject = this.root.querySelector('#taskProject');
        if (taskProject) taskProject.addEventListener('change', function () { self.loadTasks(); });
        const taskStatus = this.root.querySelector('#taskStatus');
        if (taskStatus) taskStatus.addEventListener('change', function () { self.loadTasks(); });

        const monReload = this.root.querySelector('#monReload');
        if (monReload) monReload.addEventListener('click', function () { self.loadMonitor(); });
        const monDays = this.root.querySelector('#monDays');
        if (monDays) monDays.addEventListener('change', function () { self.loadMonitor(); });

        const roleProjectFilter = this.root.querySelector('#roleProjectFilter');
        if (roleProjectFilter) roleProjectFilter.addEventListener('change', function () { self.renderRoles(); });
        const roleNewBtn = this.root.querySelector('#roleNewBtn');
        if (roleNewBtn) roleNewBtn.addEventListener('click', function () { self.openRoleEditor(null); });

        const dlvReload = this.root.querySelector('#dlvReload');
        if (dlvReload) dlvReload.addEventListener('click', function () { self.loadDeliverables(); });
        const dlvProject = this.root.querySelector('#dlvProject');
        if (dlvProject) dlvProject.addEventListener('change', function () { self.loadDeliverables(); });
        const dlvStatus = this.root.querySelector('#dlvStatus');
        if (dlvStatus) dlvStatus.addEventListener('change', function () { self.loadDeliverables(); });
    };

    TeamApp.prototype.showView = function (name) {
        this.currentView = name;
        this.root.querySelectorAll('.tm-tab').forEach(function (tab) {
            tab.classList.toggle('active', tab.getAttribute('data-view') === name);
        });
        this.root.querySelectorAll('.tm-view').forEach(function (v) {
            v.classList.toggle('active', v.id === 'tmView' + name.charAt(0).toUpperCase() + name.slice(1));
        });
        if (name === 'org') this.loadOrg();
        else if (name === 'roles') this.loadRoles();
        else if (name === 'projects') this.loadProjects();
        else if (name === 'tasks') this.loadTasks();
        else if (name === 'monitor') this.loadMonitor();
        else if (name === 'flows') this.loadFlows();
        else if (name === 'deliverables') this.loadDeliverables();
    };

    TeamApp.prototype.refresh = function () {
        if (this.currentView === 'org') { this.rolesLoaded = false; this.loadOrg(); }
        else if (this.currentView === 'roles') this.loadRoles(true);
        else if (this.currentView === 'projects') { this.projectsLoaded = false; this.loadProjects(); }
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
        return r ? (r.name || r.code || ('#' + rid)) : (rid ? ('#' + rid) : '—');
    };

    /* ================= 组织 ================= */

    TeamApp.prototype.loadOrg = function () {
        const self = this;
        const box = this.root.querySelector('#orgTree');
        const msg = this.root.querySelector('#orgMsg');
        msg.textContent = this.t('loading', '加载中…');
        this.ensureRoles().then(function (roles) {
            msg.textContent = '';
            box.innerHTML = '';
            if (!roles.length) {
                box.appendChild(el('div', 'tm-empty', self.t('noData', '暂无数据')));
                return;
            }
            // 按 parent_role_id 建树；parent 缺失/自环的节点提升为根
            const byId = {};
            roles.forEach(function (r) { byId[r.role_id] = r; });
            const childrenOf = {};
            const roots = [];
            roles.forEach(function (r) {
                const pid = parseInt(r.parent_role_id, 10) || 0;
                if (pid > 0 && byId[pid] && pid !== r.role_id) {
                    (childrenOf[pid] = childrenOf[pid] || []).push(r);
                } else {
                    roots.push(r);
                }
            });
            // seen = 已渲染集合：入口即标记，防环并保证每个节点只渲染一次
            const seen = {};
            roots.sort(function (a, b) { return (parseInt(b.is_default, 10) - parseInt(a.is_default, 10)) || (a.role_id - b.role_id); });
            roots.forEach(function (r) {
                if (!seen[r.role_id]) box.appendChild(self.orgNode(r, childrenOf, byId, seen, 0));
            });
            // 兜底：纯环/孤儿节点不在任何根的子树里，补渲染为根，避免整批消失
            roles.forEach(function (r) {
                if (!seen[r.role_id]) box.appendChild(self.orgNode(r, childrenOf, byId, seen, 0));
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
        const node = el('div', 'tm-org-node');
        const row = el('div', 'tm-org-row');
        row.appendChild(el('div', 'tm-org-ico', roleIconGlyph(role.icon)));
        const main = el('div', 'tm-org-main');
        const nameLine = el('div', 'tm-org-name');
        nameLine.appendChild(el('span', '', role.name || role.code || ('#' + role.role_id)));
        nameLine.appendChild(el('span', 'tm-org-code', role.code || ''));
        if (parseInt(role.is_default, 10) === 1) nameLine.appendChild(el('span', 'tm-badge info', '默认'));
        const stB = statusBadge(role.status === 'enabled' ? 'enabled' : 'disabled');
        nameLine.appendChild(stB);
        if (role.exec_tier) {
            const tB = el('span', 'tm-badge', role.exec_tier);
            tB.title = '执行档位（ask/plan/code）';
            nameLine.appendChild(tB);
        }
        if (role.work_mode) {
            const wB = el('span', 'tm-badge', role.work_mode);
            wB.title = '工作模式（方法论）';
            nameLine.appendChild(wB);
        }
        main.appendChild(nameLine);
        if (role.description) {
            const d = el('div', 'tm-org-desc', role.description);
            d.title = role.description;
            main.appendChild(d);
        }
        row.appendChild(main);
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

        // 子节点（seen 已在入口标记本节点；这里只过滤未渲染的孩子）
        const kids = (childrenOf[role.role_id] || []).filter(function (c) {
            return !seen[c.role_id];
        });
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
        this.ensureProjects().then(function (projects) {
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
                tr.appendChild(el('td', 'tm-mono', fmtTime(p.last_activity)));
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
        apiGet(this.apiBase + '/project?id=' + encodeURIComponent(pid)).then(function (res) {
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
        if (p.work_mode_code) head.appendChild(el('span', 'tm-badge', 'wm:' + p.work_mode_code));
        const spacer = el('span', '');
        spacer.style.flex = '1';
        head.appendChild(spacer);
        const chatBtn = el('a', 'tm-btn sm', self.t('backToChat', '去对话'));
        chatBtn.href = (self.cfg.chatUrl || '/agent/frontend/chat');
        head.appendChild(chatBtn);
        card.appendChild(head);

        const body = el('div', 'tm-card-b');
        const meta = el('div', 'tm-mono');
        meta.textContent = 'key:' + (p.project_key || '—') + ' · owner:' + (p.owner_type || '') + '#' + (p.owner_id || 0)
            + ' · workdir:' + (p.workdir || '—') + ' · created:' + fmtTime(p.created_time);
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
                    'role:' + self.roleName(s.role_id) + ' · msgs:' + s.message_count + ' · tok:' + fmtNum(s.total_tokens)));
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
                    '→ ' + self.roleName(tk.assignee_role_id) + (tk.assignee_agent_code ? ' / ' + tk.assignee_agent_code : '')
                    + ' · ' + fmtTime(tk.created_time)));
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
        msg.textContent = this.t('loading', '加载中…');
        tbody.innerHTML = '';

        const pid = projectSel ? parseInt(projectSel.value, 10) || 0 : 0;
        const status = statusSel ? statusSel.value : '';
        let qs = '?limit=100';
        if (pid > 0) qs += '&project_id=' + pid;
        if (status) qs += '&status=' + encodeURIComponent(status);

        Promise.all([
            apiGet(this.taskApi + '/tasks' + qs),
            this.ensureRoles(),
            this.ensureProjects(),
        ]).then(function (results) {
            const res = results[0];
            msg.textContent = '';
            if (!res || !res.success) {
                msg.textContent = self.t('loadFailed', '加载失败：') + ((res && res.msg) || '');
                msg.className = 'tm-msg err';
                return;
            }
            self.fillTaskProjectOptions(projectSel);
            const tasks = res.tasks || [];
            if (!tasks.length) {
                const tr = el('tr');
                const td = el('td', 'tm-empty', self.t('noData', '暂无数据'));
                td.colSpan = 7;
                tr.appendChild(td);
                tbody.appendChild(tr);
                return;
            }
            tasks.forEach(function (tk) {
                tbody.appendChild(self.taskRow(tk));
            });
        }).catch(function (e) {
            msg.textContent = self.t('loadFailed', '加载失败：') + (e && e.message ? e.message : e);
            msg.className = 'tm-msg err';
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
        const tr = el('tr');
        tr.appendChild(el('td', 'tm-mono', tk.task_id));
        tr.appendChild(el('td', '', this.projectName(tk.project_id)));
        const who = tk.assignee_agent_code || this.roleName(tk.assignee_role_id);
        tr.appendChild(el('td', '', who));
        const promptTd = el('td');
        promptTd.appendChild(el('div', '', (tk.prompt || '').slice(0, 80)));
        if (tk.error) promptTd.appendChild(el('div', 'tm-mono', String(tk.error).slice(0, 80)));
        tr.appendChild(promptTd);
        const stTd = el('td');
        stTd.appendChild(taskStatusBadge(tk.status));
        tr.appendChild(stTd);
        tr.appendChild(el('td', 'tm-mono', fmtTime(tk.created_time)));
        const actTd = el('td');
        const act = el('div', 'tm-actions');
        if (tk.status === 'awaiting_approval') {
            const ok = el('button', 'tm-btn sm primary', self.t('approve', '批准'));
            ok.type = 'button';
            ok.addEventListener('click', function () { self.approveTask(tk.task_id, ok); });
            const no = el('button', 'tm-btn sm', self.t('reject', '拒绝'));
            no.type = 'button';
            no.addEventListener('click', function () { self.rejectTask(tk.task_id, no); });
            act.appendChild(ok);
            act.appendChild(no);
        }
        actTd.appendChild(act);
        tr.appendChild(actTd);
        return tr;
    };

    TeamApp.prototype.approveTask = function (taskId, btn) {
        const self = this;
        btn.disabled = true;
        apiPost(this.taskApi + '/approve', { task_id: taskId }).then(function (res) {
            if (res && res.success) {
                self.loadTasks();
            } else {
                btn.disabled = false;
                alert((res && res.msg) || 'approve failed');
            }
        }).catch(function () {
            btn.disabled = false;
            alert('approve failed');
        });
    };

    TeamApp.prototype.rejectTask = function (taskId, btn) {
        const self = this;
        btn.disabled = true;
        apiPost(this.taskApi + '/reject', { task_id: taskId }).then(function (res) {
            if (res && res.success) {
                self.loadTasks();
            } else {
                btn.disabled = false;
                alert((res && res.msg) || 'reject failed');
            }
        }).catch(function () {
            btn.disabled = false;
            alert('reject failed');
        });
    };

    /* ================= 监控 ================= */

    TeamApp.prototype.loadMonitor = function () {
        const self = this;
        const days = (this.root.querySelector('#monDays') || {}).value || '7';
        const msg = this.root.querySelector('#monMsg');
        msg.textContent = this.t('loading', '加载中…');
        Promise.all([
            apiGet(this.monitorApi + '/overview'),
            apiGet(this.monitorApi + '/projects?days=' + days),
            apiGet(this.monitorApi + '/roles?days=' + days),
            apiGet(this.monitorApi + '/traces?limit=30&days=' + days),
        ]).then(function (results) {
            msg.textContent = '';
            const overview = (results[0] && results[0].data) || {};
            const projects = ((results[1] && results[1].data) || {}).rows || [];
            const roles = ((results[2] && results[2].data) || {}).rows || [];
            const traces = ((results[3] && results[3].data) || {}).rows || [];
            self.renderMonitorOverview(overview);
            self.renderMonitorMatrix('monProjects', projects, function (r) { return r.project_name || ('#' + r.project_id); });
            self.renderMonitorMatrix('monRoles', roles, function (r) { return r.role_name || ('#' + r.role_id); });
            self.renderTraces(traces);
        }).catch(function (e) {
            msg.textContent = self.t('loadFailed', '加载失败：') + (e && e.message ? e.message : e);
            msg.className = 'tm-msg err';
        });
    };

    TeamApp.prototype.renderMonitorOverview = function (o) {
        const box = this.root.querySelector('#monCards');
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
            ['今日成本', '¥' + fmtCost(usage.cost || 0), '7d ¥' + fmtCost(usage7.cost || 0)],
            ['告警', alerts.length, '巡检深转 ' + ((o.patrol || {}).deep_alerts || 0)],
        ];
        cards.forEach(function (c) {
            const card = el('div', 'tm-stat');
            card.appendChild(el('div', 'k', c[0]));
            card.appendChild(el('div', 'v', String(c[1])));
            card.appendChild(el('div', 's', c[2] || ''));
            box.appendChild(card);
        });
    };

    TeamApp.prototype.renderMonitorMatrix = function (tbodyId, rows, nameFn) {
        const tbody = this.root.querySelector('#' + tbodyId);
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
            tr.appendChild(el('td', '', nameFn(r)));
            tr.appendChild(el('td', '', fmtNum(r.calls)));
            tr.appendChild(el('td', '', fmtNum(r.failed)));
            tr.appendChild(el('td', '', fmtNum(r.total_tokens)));
            tr.appendChild(el('td', 'tm-mono', '¥' + fmtCost(r.cost)));
            tr.appendChild(el('td', '', (r.failure_rate || 0) + '%'));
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
    function traceKindLabel(r) {
        const key = r.event_kind || r.kind || '';
        if (TRACE_KIND_LABELS[key]) return TRACE_KIND_LABELS[key];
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
            tr.appendChild(el('td', 'tm-mono', fmtTime(r.at)));
            tr.appendChild(el('td', '', traceKindLabel(r)));
            tr.appendChild(el('td', '', (r.summary || '').slice(0, 120)));
            tr.appendChild(el('td', '', r.total_tokens ? fmtNum(r.total_tokens) : '—'));
            tr.appendChild(el('td', 'tm-mono', r.cost ? '¥' + fmtCost(r.cost) : '—'));
            tr.appendChild(el('td', 'tm-mono', r.duration_ms ? (r.duration_ms + 'ms') : '—'));
            tbody.appendChild(tr);
        });
    };

    /* ================= 流程 ================= */

    TeamApp.prototype.loadFlows = function () {
        const self = this;
        const tbody = this.root.querySelector('#flowRows');
        const msg = this.root.querySelector('#flowMsg');
        msg.textContent = this.t('loading', '加载中…');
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
            if (!flows.length) {
                const tr = el('tr');
                const td = el('td', 'tm-empty', self.t('noData', '暂无数据'));
                td.colSpan = 7;
                tr.appendChild(td);
                tbody.appendChild(tr);
                return;
            }
            flows.forEach(function (f) {
                const tr = el('tr');
                tr.appendChild(el('td', 'tm-mono', f.flow_id));
                tr.appendChild(el('td', '', f.name || '—'));
                tr.appendChild(el('td', '', self.projectName(f.project_id)));
                const stTd = el('td');
                stTd.appendChild(statusBadge(f.status));
                tr.appendChild(stTd);
                tr.appendChild(el('td', 'tm-mono', 'v' + (f.version || 0)));
                tr.appendChild(el('td', 'tm-mono', fmtTime(f.updated_time)));
                const actTd = el('td');
                const a = el('a', 'tm-btn sm', self.t('openFlow', '打开编排'));
                a.href = (self.cfg.flowUrl || '/agent/frontend/flow');
                actTd.appendChild(a);
                tr.appendChild(actTd);
                tbody.appendChild(tr);
            });
        }).catch(function (e) {
            msg.textContent = self.t('loadFailed', '加载失败：') + (e && e.message ? e.message : e);
            msg.className = 'tm-msg err';
        });
    };

    /* ================= 产出（交付物台账） ================= */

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
                const ph = el('option', '', '选择项目');
                ph.value = '';
                projSel.appendChild(ph);
                projects.forEach(function (p) {
                    const o = el('option', '', p.name || p.project_key || ('#' + p.project_id));
                    o.value = p.project_id;
                    projSel.appendChild(o);
                });
            }
            const pid = parseInt(projSel ? projSel.value : '0', 10) || 0;
            if (pid <= 0) {
                msg.textContent = '请选择项目查看交付物';
                msg.className = 'tm-msg';
                tbody.innerHTML = '';
                return;
            }
            const status = self.root.querySelector('#dlvStatus') ? self.root.querySelector('#dlvStatus').value : '';
            msg.textContent = self.t('loading', '加载中…');
            tbody.innerHTML = '';
            apiGet(self.deliverableApi + '/list?project_id=' + pid + '&status=' + encodeURIComponent(status)).then(function (res) {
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
                    const td = el('td', 'tm-empty', self.t('noData', '暂无数据'));
                    td.colSpan = 7;
                    tr.appendChild(td);
                    tbody.appendChild(tr);
                    return;
                }
                list.forEach(function (d) {
                    self._dlvRows[d.deliverable_id] = d;
                    const tr = el('tr', 'clickable');
                    tr.appendChild(el('td', 'tm-mono', d.deliverable_id));
                    tr.appendChild(el('td', '', d.name || '—'));
                    tr.appendChild(el('td', '', d.type || '—'));
                    const stTd = el('td');
                    stTd.appendChild(statusBadge(d.status));
                    tr.appendChild(stTd);
                    tr.appendChild(el('td', 'tm-mono', (d.ref_type || '') + (d.ref_id ? ':' + d.ref_id : '')));
                    tr.appendChild(el('td', 'tm-mono', fmtTime(d.created_time)));
                    tr.addEventListener('click', function () { self.renderDlvDetail(d); });
                    tbody.appendChild(tr);
                });
            }).catch(function (e) {
                msg.textContent = self.t('loadFailed', '加载失败：') + (e && e.message ? e.message : e);
                msg.className = 'tm-msg err';
            });
        }).catch(function (e) {
            msg.textContent = self.t('loadFailed', '加载失败：') + (e && e.message ? e.message : e);
            msg.className = 'tm-msg err';
        });
    };

    TeamApp.prototype.renderDlvDetail = function (d) {
        const self = this;
        const box = this.root.querySelector('#dlvDetail');
        const msg = this.root.querySelector('#dlvMsg');
        box.hidden = false;
        box.innerHTML = '';
        const card = el('div', 'tm-card');
        const head = el('div', 'tm-card-h');
        head.appendChild(el('span', '', '交付物 #' + d.deliverable_id + ' · ' + (d.name || '')));
        const closeBtn = el('button', 'tm-btn sm', '关闭');
        closeBtn.type = 'button';
        closeBtn.addEventListener('click', function () { box.hidden = true; });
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
        meta.lastChild.appendChild(statusBadge(d.status));
        meta.appendChild(metaItem('版本', /^v/i.test(String(d.version || '')) ? String(d.version) : 'v' + (d.version || '1')));
        meta.appendChild(metaItem('来源', (d.ref_type || '') + (d.ref_id ? ' · ' + d.ref_id : '')));
        meta.appendChild(metaItem('创建', fmtTime(d.created_time)));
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
                            self.renderDlvDetail(d);
                            self.loadDeliverables();
                        } else {
                            msg.textContent = (res && res.msg) || '更新失败';
                            msg.className = 'tm-msg err';
                        }
                    });
                });
                bar.appendChild(b);
            });
            body.appendChild(bar);
        }

        if (d.content) {
            const pre = el('pre');
            pre.style.cssText = 'white-space:pre-wrap;word-break:break-word;background:var(--tm-bg,#f6f7f9);border:1px solid var(--tm-line,#e5e7eb);border-radius:8px;padding:12px;font-size:13px;max-height:480px;overflow:auto';
            pre.textContent = d.content;
            body.appendChild(pre);
        } else {
            body.appendChild(el('div', 'tm-empty', '（无正文内容）'));
        }
        card.appendChild(body);
        box.appendChild(card);
        box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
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
        // 按项目分组展示
        const groupOrder = [];
        const groupMap = {};
        ordered.forEach(function (item) {
            const pid = item.role.project_id || 0;
            if (!groupMap[pid]) { groupMap[pid] = []; groupOrder.push(pid); }
            groupMap[pid].push(item);
        });
        groupOrder.sort(function (a, b) { return (a === 0 ? -1 : b === 0 ? 1 : a - b); });

        listEl.innerHTML = '';
        if (!ordered.length) {
            listEl.appendChild(el('div', 'tm-msg', '暂无角色——点「＋ 新建角色」或让节点助手生成'));
            return;
        }
        groupOrder.forEach(function (pid) {
            const g = groupMap[pid];
            const wrap = el('div', 'tm-card');
            const head = el('div', 'tm-card-h', self.projectLabel(pid));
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
                if (parseInt(r.is_default, 10)) nameLine.appendChild(el('span', 'tm-badge info', '默认'));
                if (r.agent_code) nameLine.appendChild(el('span', 'tm-badge', r.agent_code));
                if (r.work_mode) {
                    const wB = el('span', 'tm-badge', r.work_mode);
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
                ops.appendChild(mkBtn('编辑', function () { self.openRoleEditor(r); }));
                ops.appendChild(mkBtn(r.status === 'enabled' ? '停用' : '启用', function () { self.toggleRole(r); }));
                ops.appendChild(mkBtn('删除', function () { self.deleteRole(r); }, 'danger'));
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
        this.ensureRoleMeta().then(function () {
            const meta = self.roleMeta || {};
            const isEdit = !!(role && role.role_id);
            const old = document.getElementById('tmRoleModal');
            if (old) old.remove();

            const overlay = el('div', 'tm-modal-overlay');
            overlay.id = 'tmRoleModal';
            const box = el('div', 'tm-modal');
            box.appendChild(el('div', 'tm-modal-title', isEdit ? '编辑角色' : '新建角色'));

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
                s.value = String(value || '');
                return s;
            };

            const fCode = mkField('代码 code', inp(role && role.code, '小写字母/数字/下划线'));
            const fName = mkField('名称', inp(role && role.name));
            const fDesc = mkField('描述', inp(role && role.description));
            const parentOpts = [{ v: '0', t: '（顶层）' }];
            self.mgmtRoles.forEach(function (r) {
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
            box.appendChild(grid);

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

            const close = function () { overlay.remove(); };
            overlay.addEventListener('click', function (e) { if (e.target === overlay) close(); });
            cancel.addEventListener('click', close);
            save.addEventListener('click', function () {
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
                    skills: skills,
                    permissions: [],
                    plugins: [],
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
                        self.loadRoles(true);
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

    TeamApp.prototype.toggleRole = function (role) {
        const self = this;
        apiPost(this.roleApi + '/toggle', { role_id: role.role_id }).then(function (res) {
            if (res && res.success) self.loadRoles(true);
            else alert((res && res.msg) || '操作失败');
        });
    };

    TeamApp.prototype.deleteRole = function (role) {
        const self = this;
        if (!confirm('确定删除角色「' + (role.name || role.code) + '」？关联会话将失去角色绑定。')) return;
        apiPost(this.roleApi + '/delete', { role_id: role.role_id }).then(function (res) {
            if (res && res.success) self.loadRoles(true);
            else alert((res && res.msg) || '删除失败');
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
