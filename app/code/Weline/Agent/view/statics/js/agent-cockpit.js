/**
 * 驾驶舱总览页（Weline_Agent）
 *
 * 一屏聚合：各项目流程状态 / 待办审批（任务·产物·运行·工具授权）/ 今日待办 / 流程矩阵。
 * 数据源：/agent/api/v1/cockpit/summary（只读聚合）。
 * 审批动作复用既有 API：/agent/api/v1/task/{approve,reject}、/agent/api/v1/deliverable/status。
 * 渲染层：动态内容一律 DOM 构建 + textContent，不经 innerHTML 注入。
 */
(function () {
    'use strict';

    var API = '/agent/api/v1/cockpit';
    var TASK_API = '/agent/api/v1/task';
    var DELIV_API = '/agent/api/v1/deliverable';
    var REFRESH_MS = 30000;

    // ---------- 基础工具 ----------
    function apiGet(path) {
        return fetch(path + (path.indexOf('?') >= 0 ? '&' : '?') + '_=' + Date.now(), {
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin',
        }).then(function (r) {
            if (!r.ok) {
                if (r.status === 401 || r.status === 403) throw new Error('登录已过期或无权限，请刷新页面重新登录');
                if (r.status >= 500) throw new Error('服务异常（HTTP ' + r.status + '），请稍后重试');
                throw new Error('请求失败（HTTP ' + r.status + '）');
            }
            return r.json().catch(function () {
                throw new Error('服务返回了非 JSON 内容，可能是登录跳转或服务异常');
            });
        });
    }

    function apiPost(path, body) {
        return fetch(path, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(body || {}),
            credentials: 'same-origin',
        }).then(function (r) {
            return r.json().catch(function () {
                throw new Error('服务返回了非 JSON 内容（HTTP ' + r.status + '）');
            });
        });
    }

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = String(text);
        return n;
    }

    function clear(node) {
        while (node && node.firstChild) node.removeChild(node.firstChild);
    }

    function notify(msg, type) {
        if (window.agentToast) {
            window.agentToast.show(msg, type || 'error');
        } else {
            window['alert'](msg);
        }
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

    function fmtClock(ts) {
        ts = parseInt(ts, 10) || 0;
        if (!ts) return '—';
        var d = new Date(ts * 1000);
        var p = function (n) { return n < 10 ? '0' + n : '' + n; };
        return p(d.getHours()) + ':' + p(d.getMinutes());
    }

    function fmtDateTime(ts) {
        ts = parseInt(ts, 10) || 0;
        if (!ts) return '—';
        var d = new Date(ts * 1000);
        var p = function (n) { return n < 10 ? '0' + n : '' + n; };
        return (d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
    }

    function fmtAgo(ts) {
        ts = parseInt(ts, 10) || 0;
        if (!ts) return '从未';
        var s = Math.max(0, Math.floor(Date.now() / 1000) - ts);
        if (s < 60) return '刚刚';
        if (s < 3600) return Math.floor(s / 60) + ' 分钟前';
        if (s < 86400) return Math.floor(s / 3600) + ' 小时前';
        return Math.floor(s / 86400) + ' 天前';
    }

    function fmtAge(seconds) {
        seconds = parseInt(seconds, 10) || 0;
        if (seconds < 60) return '刚刚';
        if (seconds < 3600) return Math.floor(seconds / 60) + ' 分钟';
        if (seconds < 86400) return Math.floor(seconds / 3600) + ' 小时';
        return Math.floor(seconds / 86400) + ' 天';
    }

    // ---------- 状态语义 ----------
    var FLOW_STATUS = { active: '启用', draft: '草稿', paused: '暂停', disabled: '停用' };
    var RUN_STATUS = { queued: '排队中', running: '执行中', awaiting_approval: '待审批', done: '已完成', failed: '失败', cancelled: '已取消' };
    var TASK_STATUS = RUN_STATUS;
    var DELIV_STATUS = { draft: '草稿', review: '待复核', approved: '已批准', published: '已发布', archived: '已归档' };

    function flowTone(f) {
        if (f.running_count > 0) return 'run';
        if (f.awaiting_count > 0) return 'warn';
        if (f.failed_24h > 0) return 'danger';
        if (f.status === 'active') return 'ok';
        if (f.status === 'paused') return 'warn';
        return 'info';
    }

    function runTone(status) {
        if (status === 'running' || status === 'queued') return 'run';
        if (status === 'awaiting_approval') return 'warn';
        if (status === 'failed') return 'danger';
        if (status === 'done') return 'ok';
        return 'info';
    }

    function delivTone(status) {
        if (status === 'review') return 'info';
        if (status === 'approved' || status === 'published') return 'ok';
        if (status === 'archived') return 'warn';
        return 'info';
    }

    function statusPill(label, tone) {
        var p = el('span', 'ck-pill', label);
        if (tone) p.dataset.tone = tone;
        return p;
    }

    function dot(tone) {
        var d = el('span', 'ck-dot');
        if (tone) d.dataset.tone = tone;
        return d;
    }

    // ---------- 应用 ----------
    function CockpitApp(root) {
        this.root = root;
        this.data = null;
        this.projectOptions = [];
        this.tab = 'board';
        this.projectFilter = 0;
        this.windowDays = 7;
        this.inboxFilter = 'all';
        this.flowFilter = 'all';
        this.flowSearch = '';
        this.auto = true;
        this.loading = false;
        this.timer = null;

        var self = this;
        this.$kpis = root.querySelector('#ckKpis');
        this.$warnings = root.querySelector('#ckWarnings');
        this.$projects = root.querySelector('#ckProjects');
        this.$today = root.querySelector('#ckToday');
        this.$todayCount = root.querySelector('#ckTodayCount');
        this.$approvals = root.querySelector('#ckApprovals');
        this.$inboxBadge = root.querySelector('#ckInboxBadge');
        this.$inboxCount = root.querySelector('#ckInboxCount');
        this.$inboxFilters = root.querySelector('#ckInboxFilters');
        this.$flowGroups = root.querySelector('#ckFlowGroups');
        this.$flowFilters = root.querySelector('#ckFlowFilters');
        this.$flowSearch = root.querySelector('#ckFlowSearch');
        this.$projectFilter = root.querySelector('#ckProjectFilter');
        this.$window = root.querySelector('#ckWindow');
        this.$auto = root.querySelector('#ckAuto');
        this.$updated = root.querySelector('#ckUpdatedAt');
        this.$loading = root.querySelector('#ckLoading');
        this.$fatal = root.querySelector('#ckFatal');
        this.$fatalMsg = root.querySelector('#ckFatalMsg');
        this.$tabs = root.querySelector('#ckTabs');
        this.$side = root.querySelector('#ckSide');
        this.$backdrop = root.querySelector('#ckBackdrop');

        this.bind();
        this.applyHash();
        this.setTab(this.tab, true);
        this.load();
    }

    CockpitApp.prototype.bind = function () {
        var self = this;

        if (this.$tabs) {
            this.$tabs.addEventListener('click', function (e) {
                var b = e.target.closest('.ck-tab');
                if (!b) return;
                self.setTab(b.dataset.tab, false);
            });
            this.$tabs.addEventListener('keydown', function (e) {
                if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
                var order = ['board', 'inbox', 'flows'];
                var i = order.indexOf(self.tab);
                i = (i + (e.key === 'ArrowRight' ? 1 : -1) + order.length) % order.length;
                self.setTab(order[i], false);
                var next = self.$tabs.querySelector('[data-tab="' + order[i] + '"]');
                if (next) next.focus();
                e.preventDefault();
            });
        }

        var refresh = this.root.querySelector('#ckRefresh');
        if (refresh) refresh.addEventListener('click', function () { self.load(true); });
        var retry = this.root.querySelector('#ckRetry');
        if (retry) retry.addEventListener('click', function () { self.load(true); });

        if (this.$auto) {
            this.$auto.addEventListener('change', function () {
                self.auto = !!self.$auto.checked;
                self.scheduleRefresh();
            });
        }
        if (this.$window) {
            this.$window.addEventListener('change', function () {
                self.windowDays = parseInt(self.$window.value, 10) || 7;
                self.load();
            });
        }
        if (this.$projectFilter) {
            this.$projectFilter.addEventListener('change', function () {
                self.projectFilter = parseInt(self.$projectFilter.value, 10) || 0;
                // 服务端按项目过滤（列表有扫描上限，纯前端过滤会显示不完整数据）
                self.load();
            });
        }
        if (this.$inboxFilters) {
            this.$inboxFilters.addEventListener('click', function (e) {
                var c = e.target.closest('.ck-chip');
                if (!c) return;
                self.inboxFilter = c.dataset.filter || 'all';
                self.renderInbox();
            });
        }
        if (this.$flowFilters) {
            this.$flowFilters.addEventListener('click', function (e) {
                var c = e.target.closest('.ck-chip');
                if (!c) return;
                self.flowFilter = c.dataset.filter || 'all';
                self.renderFlows();
            });
        }
        if (this.$flowSearch) {
            this.$flowSearch.addEventListener('input', function () {
                self.flowSearch = String(self.$flowSearch.value || '').trim().toLowerCase();
                self.renderFlows();
            });
        }

        if (this.$kpis) {
            this.$kpis.addEventListener('click', function (e) {
                var card = e.target.closest('[data-goto]');
                if (!card) return;
                var goto = card.dataset.goto;
                if (goto === 'inbox') {
                    self.inboxFilter = card.dataset.filter || 'all';
                    self.setTab('inbox', false);
                } else {
                    self.flowFilter = card.dataset.filter || 'all';
                    self.setTab('flows', false);
                }
            });
            this.$kpis.addEventListener('keydown', function (e) {
                if (e.key !== 'Enter' && e.key !== ' ') return;
                var card = e.target.closest('[data-goto]');
                if (!card) return;
                e.preventDefault();
                card.click();
            });
        }

        if (this.$projects) {
            this.$projects.addEventListener('click', function (e) {
                var link = e.target.closest('[data-goto-tab]');
                if (link) {
                    e.preventDefault();
                    var tab = link.dataset.gotoTab;
                    if (tab === 'inbox') self.inboxFilter = link.dataset.filter || 'all';
                    if (tab === 'flows') self.flowFilter = link.dataset.filter || 'all';
                    self.setTab(tab, false);
                    return;
                }
                var row = e.target.closest('.ck-mini-flow');
                if (row && row.dataset.flowId) {
                    window.open('/agent/frontend/flow?flow_id=' + encodeURIComponent(row.dataset.flowId), '_blank', 'noopener');
                }
            });
        }

        if (this.$approvals) {
            this.$approvals.addEventListener('click', function (e) {
                var toggle = e.target.closest('[data-toggle-detail]');
                if (toggle) {
                    var card = toggle.closest('.ck-approval');
                    var detail = card ? card.querySelector('.ck-approval-detail') : null;
                    if (detail) {
                        var open = detail.hidden;
                        detail.hidden = !open;
                        toggle.textContent = open ? '▾ 收起详情' : '▸ 展开详情';
                    }
                    return;
                }
                var btn = e.target.closest('button[data-act]');
                if (btn) self.onApprovalAction(btn);
            });
        }

        if (this.$flowGroups) {
            this.$flowGroups.addEventListener('click', function (e) {
                var row = e.target.closest('.ck-flow-row[data-flow-id]');
                if (row) {
                    window.open('/agent/frontend/flow?flow_id=' + encodeURIComponent(row.dataset.flowId), '_blank', 'noopener');
                }
            });
        }

        // 移动端侧栏
        var menuBtn = this.root.querySelector('#ckMenuBtn');
        if (menuBtn && this.$side) {
            menuBtn.addEventListener('click', function () {
                var open = self.$side.classList.toggle('open');
                if (self.$backdrop) self.$backdrop.classList.toggle('show', open);
            });
        }
        if (this.$backdrop) {
            this.$backdrop.addEventListener('click', function () {
                if (self.$side) self.$side.classList.remove('open');
                self.$backdrop.classList.remove('show');
            });
        }
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && self.$side) {
                self.$side.classList.remove('open');
                if (self.$backdrop) self.$backdrop.classList.remove('show');
            }
        });

        // 图标栏刷新动作
        document.addEventListener('agentdock:action', function (e) {
            if (((e.detail || {}).action || '') === 'cockpit-refresh') self.load(true);
        });

        document.addEventListener('visibilitychange', function () {
            if (!document.hidden && self.auto) self.load();
            else if (document.hidden) self.clearTimer();
        });

        window.addEventListener('hashchange', function () {
            self.applyHash();
            self.setTab(self.tab, true);
        });
    };

    CockpitApp.prototype.applyHash = function () {
        var h = String(window.location.hash || '').replace('#', '');
        if (h === 'inbox' || h === 'flows' || h === 'board') this.tab = h;
    };

    CockpitApp.prototype.setTab = function (tab, silent) {
        if (['board', 'inbox', 'flows'].indexOf(tab) < 0) tab = 'board';
        this.tab = tab;
        if (this.$tabs) {
            Array.prototype.forEach.call(this.$tabs.querySelectorAll('.ck-tab'), function (b) {
                var on = b.dataset.tab === tab;
                b.classList.toggle('is-active', on);
                b.setAttribute('aria-selected', on ? 'true' : 'false');
                b.setAttribute('tabindex', on ? '0' : '-1');
            });
        }
        var self = this;
        ['board', 'inbox', 'flows'].forEach(function (v) {
            var node = self.root.querySelector('[data-view="' + v + '"]');
            if (node) node.hidden = v !== tab;
        });
        if (!silent) {
            try {
                if (tab === 'board') {
                    history.replaceState(null, '', window.location.pathname + window.location.search);
                } else {
                    history.replaceState(null, '', '#' + tab);
                }
            } catch (e) { /* noop */ }
        }
        // 进入视图时按最新筛选状态重绘（KPI 卡/项目卡跳转会先改 filter 再切 tab）
        if (this.data) {
            if (tab === 'inbox') this.renderInbox();
            if (tab === 'flows') this.renderFlows();
        }
    };

    CockpitApp.prototype.scheduleRefresh = function () {
        this.clearTimer();
        if (!this.auto || document.hidden) return;
        var self = this;
        this.timer = setTimeout(function () { self.load(); }, REFRESH_MS);
    };

    CockpitApp.prototype.clearTimer = function () {
        if (this.timer) {
            clearTimeout(this.timer);
            this.timer = null;
        }
    };

    CockpitApp.prototype.load = function (manual) {
        var self = this;
        if (this.loading) return;
        this.loading = true;
        if (!this.data) {
            this.showSkeleton();
        } else if (manual) {
            this.$updated.textContent = '刷新中…';
        }
        apiGet(API + '/summary?days=' + this.windowDays + (this.projectFilter ? '&project_id=' + this.projectFilter : ''))
            .then(function (res) {
                if (!res || !res.success || !res.data) {
                    throw new Error((res && res.msg) || '驾驶舱数据加载失败');
                }
                self.data = res.data;
                self.$fatal.hidden = true;
                self.renderAll(true);
                self.$updated.textContent = '更新于 ' + fmtClock(Math.floor(Date.now() / 1000));
            })
            .catch(function (err) {
                if (!self.data) {
                    self.showFatal(err && err.message ? err.message : String(err));
                } else {
                    notify((err && err.message) || '刷新失败', 'error');
                }
            })
            .then(function () {
                self.loading = false;
                if (self.$loading) self.$loading.hidden = true;
                self.scheduleRefresh();
            });
    };

    CockpitApp.prototype.showSkeleton = function () {
        if (!this.$projects) return;
        clear(this.$projects);
        for (var i = 0; i < 4; i++) {
            this.$projects.appendChild(el('div', 'ck-skeleton'));
        }
        if (this.$loading) this.$loading.hidden = false;
    };

    CockpitApp.prototype.showFatal = function (msg) {
        if (this.$fatalMsg) this.$fatalMsg.textContent = msg;
        if (this.$fatal) this.$fatal.hidden = false;
        if (this.$loading) this.$loading.hidden = true;
    };

    CockpitApp.prototype.renderAll = function (rebuildProjectFilter) {
        if (!this.data) return;
        if (rebuildProjectFilter !== false) this.renderProjectFilter();
        this.renderWarnings();
        this.renderKpis();
        this.renderBoard();
        this.renderToday();
        this.renderInbox();
        this.renderFlows();
        this.renderBadge();
    };

    CockpitApp.prototype.renderWarnings = function () {
        var box = this.$warnings;
        if (!box) return;
        var labels = {
            projects: '项目清单', flows: '流程清单', flow_stats: '流程统计',
            runs: '运行记录', active_runs: '运行记录',
            tasks_awaiting: '任务', tasks_recent: '任务', tasks_finished: '任务', tasks_active: '任务',
            deliverables_review: '交付物', deliverables_recent: '交付物',
            schedules: '定时调度', tool_approvals: '工具授权', roles: '角色目录',
            today_tasks: '今日统计', today_runs: '今日统计', count: '指标计数',
            runs_limit: '运行记录（达到上限）', schedules_limit: '定时调度（达到上限）',
            tool_approvals_limit: '工具授权（达到上限）', today_limit: '今日统计（达到上限）',
            today_items_limit: '今日待办（已截断）', approvals_limit: '待办队列（已截断）',
        };
        var keys = (this.data && this.data.warnings) || [];
        if (!keys.length) {
            box.hidden = true;
            box.textContent = '';
            return;
        }
        var seen = {};
        var names = [];
        keys.forEach(function (k) {
            if (seen[k]) return;
            seen[k] = 1;
            names.push(labels[k] || k);
        });
        box.hidden = false;
        box.textContent = '⚠ 部分数据加载失败：' + names.join('、') + '（其余数据正常显示，可刷新重试）';
    };

    CockpitApp.prototype.filteredProjects = function () {
        var pid = this.projectFilter;
        return (this.data.projects || []).filter(function (p) { return !pid || p.project_id === pid; });
    };

    CockpitApp.prototype.filteredApprovals = function () {
        var pid = this.projectFilter;
        return (this.data.approvals || []).filter(function (a) { return !pid || a.project_id === pid; });
    };

    CockpitApp.prototype.filteredFlows = function () {
        var pid = this.projectFilter;
        return (this.data.flows || []).filter(function (f) { return !pid || f.project_id === pid; });
    };

    CockpitApp.prototype.filteredToday = function () {
        var pid = this.projectFilter;
        return (this.data.today || []).filter(function (t) { return !pid || (parseInt(t.project_id, 10) || 0) === pid; });
    };

    CockpitApp.prototype.renderProjectFilter = function () {
        var sel = this.$projectFilter;
        if (!sel) return;
        // 过滤响应只含目标项目：用上一次全量响应的项目列表保持下拉完整
        if (!this.projectFilter) {
            this.projectOptions = (this.data.projects || []).slice();
        }
        var cur = this.projectFilter;
        while (sel.options.length > 1) sel.remove(1);
        var self = this;
        (this.projectOptions || []).forEach(function (p) {
            var o = el('option', '', (p.project_id ? '📁 ' : '🏢 ') + (p.name || ('#' + p.project_id)));
            o.value = String(p.project_id);
            sel.appendChild(o);
        });
        sel.value = String(cur);
        if (sel.value !== String(cur)) {
            sel.value = '0';
            self.projectFilter = 0;
        }
    };

    CockpitApp.prototype.kpis = function () {
        var k = (this.data && this.data.kpis) || {};
        if (!this.projectFilter) return k;
        // 项目过滤时从项目聚合重算（KPI 带跟随筛选，不展示全局数冒充当前视图）
        var out = {
            tasks_awaiting: 0, deliverables_review: 0, runs_active: 0, runs_failed_24h: 0,
            schedules_today: 0, tasks_done_today: 0, tasks_failed_today: 0,
            runs_done_today: 0, runs_failed_today: 0,
            tasks_running: 0, approvals_total: 0, deliverables_approved_today: 0,
            runs_awaiting: 0, schedules_enabled: k.schedules_enabled || 0,
            projects_active: 0, flows_total: 0, flows_active: 0,
        };
        this.filteredProjects().forEach(function (p) {
            out.tasks_awaiting += p.tasks_awaiting || 0;
            out.tasks_running += p.tasks_running || 0;
            out.tasks_done_today += p.tasks_done_today || 0;
            out.tasks_failed_today += p.tasks_failed_today || 0;
            out.runs_done_today += p.runs_done_today || 0;
            out.runs_failed_today += p.runs_failed_today || 0;
            out.deliverables_review += p.deliverables_review || 0;
            out.deliverables_approved_today += p.deliverables_approved_today || 0;
            out.runs_active += p.runs_running || 0;
            out.runs_awaiting += p.runs_awaiting || 0;
            out.runs_failed_24h += p.runs_failed_24h || 0;
            out.schedules_today += p.schedules_today || 0;
            out.approvals_total += p.approvals || 0;
            out.flows_total += p.flow_total || 0;
            out.flows_active += p.flow_active || 0;
            if (p.status === 'active') out.projects_active++;
        });
        return out;
    };

    CockpitApp.prototype.renderKpis = function () {
        if (!this.$kpis) return;
        var k = this.kpis();
        var cards = [
            { label: '待审批任务', value: k.tasks_awaiting, sub: '共 ' + (k.approvals_total || 0) + ' 条待办', tone: (k.tasks_awaiting || 0) > 0 ? 'accent' : 'info', goto: 'inbox', filter: 'task' },
            { label: '待复核产物', value: k.deliverables_review, sub: '今日已批 ' + (k.deliverables_approved_today || 0), tone: (k.deliverables_review || 0) > 0 ? 'info' : 'ok', goto: 'inbox', filter: 'deliverable' },
            { label: '异常运行 · 24h', value: k.runs_failed_24h, sub: '今日失败 ' + (k.runs_failed_today || 0), tone: (k.runs_failed_24h || 0) > 0 ? 'danger' : 'ok', goto: 'flows', filter: 'failed' },
            { label: '运行中', value: k.runs_active, sub: '执行中任务 ' + (k.tasks_running || 0), tone: (k.runs_active || 0) > 0 ? 'run' : 'ok', goto: 'flows', filter: 'running' },
            { label: '今日定时', value: k.schedules_today, sub: '启用调度 ' + (k.schedules_enabled || 0), tone: (k.schedules_today || 0) > 0 ? 'warn' : 'info', goto: 'flows', filter: 'all' },
        ];
        clear(this.$kpis);
        cards.forEach(function (c) {
            var card = el('div', 'ck-kpi ck-kpi--action');
            card.dataset.tone = c.tone;
            card.dataset.goto = c.goto;
            card.dataset.filter = c.filter;
            card.setAttribute('role', 'button');
            card.setAttribute('tabindex', '0');
            card.appendChild(el('div', 'ck-kpi-label', c.label));
            card.appendChild(el('div', 'ck-kpi-value', fmtNum(c.value)));
            card.appendChild(el('div', 'ck-kpi-sub', c.sub));
            this.$kpis.appendChild(card);
        }, this);
    };

    CockpitApp.prototype.renderBadge = function () {
        var pending = this.filteredApprovals().length;
        if (!this.$inboxBadge) return;
        this.$inboxBadge.hidden = pending <= 0;
        this.$inboxBadge.textContent = String(pending);
        this.$inboxBadge.dataset.zero = pending > 0 ? '0' : '1';
    };

    CockpitApp.prototype.renderBoard = function () {
        var self = this;
        if (!this.$projects) return;
        clear(this.$projects);
        var projects = this.filteredProjects();
        if (!projects.length) {
            this.$projects.appendChild(this.empty('📁', '暂无项目', '在「团队 → 项目」里新建项目后，流程与任务会归到项目下。'));
            return;
        }
        projects.forEach(function (p) {
            var card = el('article', 'ck-project');
            var head = el('div', 'ck-project-head');
            var name = el('div', 'ck-project-name');
            name.appendChild(el('span', 'ck-folder', p.project_id ? '📁' : '🏢'));
            name.appendChild(el('span', '', p.name || ('#' + p.project_id)));
            name.appendChild(el('span', 'ck-project-id', '#' + p.project_id));
            head.appendChild(name);
            head.appendChild(statusPill(p.status === 'active' ? '活跃' : '归档', p.status === 'active' ? 'ok' : 'info'));
            if (p.workdir) head.appendChild(el('span', 'ck-project-workdir', p.workdir));
            card.appendChild(head);

            var stats = el('div', 'ck-project-stats');
            stats.appendChild(self.stat('流程', (p.flow_active || 0) + '/' + (p.flow_total || 0), ''));
            stats.appendChild(self.stat('在跑', p.runs_running || 0, (p.runs_running || 0) > 0 ? 'run' : ''));
            stats.appendChild(self.stat('待批', p.tasks_awaiting || 0, (p.tasks_awaiting || 0) > 0 ? 'accent' : ''));
            stats.appendChild(self.stat('失败24h', p.runs_failed_24h || 0, (p.runs_failed_24h || 0) > 0 ? 'danger' : ''));
            stats.appendChild(self.stat('待复核', p.deliverables_review || 0, (p.deliverables_review || 0) > 0 ? 'warn' : ''));
            stats.appendChild(self.stat('今日定时', p.schedules_today || 0, ''));
            if (p.last_activity) stats.appendChild(self.stat('最近活动', fmtAgo(p.last_activity), ''));
            card.appendChild(stats);

            var list = el('div', 'ck-project-flows');
            if (!(p.flows || []).length) {
                list.appendChild(el('div', 'ck-project-empty', '该项目下还没有流程'));
            } else {
                (p.flows || []).forEach(function (f) {
                    var row = el('div', 'ck-mini-flow');
                    row.dataset.flowId = String(f.flow_id);
                    row.title = '打开流程画布 #' + f.flow_id + ' ' + (f.name || '');
                    row.appendChild(dot(flowTone(f)));
                    row.appendChild(el('span', 'ck-mini-flow-name', f.name || ('流程 #' + f.flow_id)));
                    var meta = el('span', 'ck-mini-meta');
                    meta.appendChild(el('span', '', (f.node_count || 0) + '节点'));
                    if (f.running_count > 0) meta.appendChild(el('span', 'live', '▶' + f.running_count));
                    if (f.awaiting_count > 0) meta.appendChild(el('span', 'hot', '待批' + f.awaiting_count));
                    if (f.failed_24h > 0) meta.appendChild(el('span', 'fail', '✕' + f.failed_24h));
                    meta.appendChild(el('span', '', f.last_run_at ? fmtAgo(f.last_run_at) : '未运行'));
                    row.appendChild(meta);
                    list.appendChild(row);
                });
            }
            card.appendChild(list);

            var foot = el('div', 'ck-project-foot');
            var left = el('span', '', '');
            var a1 = el('a', '', '流程矩阵 →');
            a1.href = '#';
            a1.dataset.gotoTab = 'flows';
            a1.dataset.filter = 'all';
            left.appendChild(a1);
            foot.appendChild(left);
            var right = el('span', '', '');
            if ((p.approvals || 0) > 0) {
                var a2 = el('a', '', (p.approvals || 0) + ' 条待办审批 →');
                a2.href = '#';
                a2.dataset.gotoTab = 'inbox';
                a2.dataset.filter = 'all';
                right.appendChild(a2);
            } else {
                right.appendChild(el('span', 'ck-muted', '无待办'));
            }
            foot.appendChild(right);
            card.appendChild(foot);
            self.$projects.appendChild(card);
        });
    };

    CockpitApp.prototype.stat = function (label, value, tone) {
        var s = el('span', 'ck-stat');
        if (tone) s.dataset.tone = tone;
        s.appendChild(document.createTextNode(label + ' '));
        s.appendChild(el('b', '', value));
        return s;
    };

    CockpitApp.prototype.renderToday = function () {
        if (!this.$today) return;
        clear(this.$today);
        var items = this.filteredToday();
        if (this.$todayCount) this.$todayCount.textContent = items.length ? items.length + ' 项' : '';
        if (!items.length) {
            this.$today.appendChild(this.empty('☕', '今天没有待办', '没有待审批、失败运行或到点调度。'));
            return;
        }
        var icons = { approval: '⚖', failed: '✕', running: '▶', schedule: '⏱' };
        var self = this;
        items.forEach(function (t) {
            var row = el('div', 'ck-today-item');
            row.dataset.bucket = t.bucket;
            row.appendChild(el('span', 'ck-today-icon', icons[t.bucket] || '•'));
            var body = el('div', 'ck-today-body');
            var title = el('div', 'ck-today-title');
            if (t.deep_link) {
                var a = el('a', '', t.title);
                a.href = t.deep_link;
                if (t.kind !== 'run' && t.kind !== 'schedule') a.target = '_blank';
                a.rel = 'noopener';
                title.appendChild(a);
            } else {
                title.textContent = t.title;
            }
            body.appendChild(title);
            var meta = el('div', 'ck-today-meta');
            meta.appendChild(el('span', '', t.meta || ''));
            body.appendChild(meta);
            row.appendChild(body);
            row.appendChild(el('span', 'ck-today-time', t.bucket === 'schedule' ? fmtClock(t.time) : fmtAgo(t.time)));
            self.$today.appendChild(row);
        });
    };

    CockpitApp.prototype.renderInbox = function () {
        if (!this.$approvals) return;
        var self = this;
        var all = this.filteredApprovals();
        var counts = { all: all.length, task: 0, deliverable: 0, run: 0, tool: 0 };
        all.forEach(function (a) { counts[a.kind] = (counts[a.kind] || 0) + 1; });

        if (this.$inboxFilters) {
            Array.prototype.forEach.call(this.$inboxFilters.querySelectorAll('.ck-chip'), function (c) {
                var f = c.dataset.filter || 'all';
                c.classList.toggle('is-active', f === self.inboxFilter);
                var n = c.querySelector('[data-count]');
                if (n) n.textContent = String(counts[f] || 0);
            });
        }

        var list = this.inboxFilter === 'all' ? all : all.filter(function (a) { return a.kind === self.inboxFilter; });
        if (this.$inboxCount) this.$inboxCount.textContent = '显示 ' + list.length + ' / ' + all.length + ' 条';
        clear(this.$approvals);

        if (!list.length) {
            var emptyMap = {
                all: ['✅', '没有待办审批', '所有任务、产物与运行都已处理。'],
                task: ['✅', '没有待审批任务', '派单任务都已放行或完成。'],
                deliverable: ['✅', '没有待复核产物', '交付物台账里没有 review 状态的条目。'],
                run: ['✅', '没有待审批的运行', '流程运行没有被人工闸卡住。'],
                tool: ['✅', '没有工具授权请求', '危险工具调用都已有结论。'],
            };
            var empty = emptyMap[this.inboxFilter] || emptyMap.all;
            this.$approvals.appendChild(this.empty(empty[0], empty[1], empty[2]));
            return;
        }

        list.forEach(function (a) {
            self.$approvals.appendChild(self.approvalCard(a));
        });
    };

    CockpitApp.prototype.approvalCard = function (a) {
        var card = el('article', 'ck-approval');
        card.dataset.kind = a.kind;
        card.dataset.id = String(a.id);

        var main = el('div', 'ck-approval-main');
        var iconMap = { task: '⚖', deliverable: '📦', run: '🧵', tool: '🔧' };
        main.appendChild(el('div', 'ck-approval-icon', iconMap[a.kind] || '•'));
        var body = el('div', 'ck-approval-body');
        var head = el('div', 'ck-approval-head');
        head.appendChild(el('span', 'ck-approval-title', a.title || ('#' + a.id)));
        head.appendChild(statusPill(a.status_label || a.status || '', a.kind === 'task' ? 'accent' : (a.kind === 'deliverable' ? 'info' : 'warn')));
        if (a.project_name) head.appendChild(statusPill(a.project_name, ''));
        body.appendChild(head);
        if (a.excerpt) body.appendChild(el('div', 'ck-approval-excerpt', a.excerpt));
        var meta = el('div', 'ck-approval-meta');
        meta.appendChild(el('span', '', '#' + a.id));
        meta.appendChild(el('span', '', '等待 ' + fmtAge(a.age_seconds)));
        if (a.assignee) meta.appendChild(el('span', '', '负责：' + a.assignee));
        if (a.created_time) meta.appendChild(el('span', '', fmtDateTime(a.created_time)));
        body.appendChild(meta);
        main.appendChild(body);
        card.appendChild(main);

        var actions = el('div', 'ck-approval-actions');
        var hasDetail = a.detail && Object.keys(a.detail).length > 0;
        if (a.kind === 'task') {
            actions.appendChild(this.actBtn('批准并执行', 'approve', a, 'ck-btn ck-btn--accent'));
            actions.appendChild(this.actBtn('拒绝', 'reject', a, 'ck-btn ck-btn--danger'));
        } else if (a.kind === 'deliverable') {
            actions.appendChild(this.actBtn('批准', 'approve', a, 'ck-btn ck-btn--accent'));
            actions.appendChild(this.actBtn('退回草稿', 'draft', a, 'ck-btn'));
        } else if (a.kind === 'tool') {
            actions.appendChild(el('span', 'ck-muted', '工具授权有时限，请到来源会话处理'));
        }
        actions.appendChild(el('span', 'ck-spacer'));
        if (a.deep_link) {
            var linkLabel = a.kind === 'run' ? '打开流程画布 ↗' : (a.kind === 'deliverable' ? '打开来源会话 ↗' : '打开发起会话 ↗');
            var open = el('a', 'ck-link', linkLabel);
            open.href = a.deep_link;
            open.target = '_blank';
            open.rel = 'noopener';
            actions.appendChild(open);
        }
        if (hasDetail) {
            var toggle = el('button', 'ck-approval-toggle', '▸ 展开详情');
            toggle.type = 'button';
            toggle.dataset.toggleDetail = '1';
            actions.appendChild(toggle);
        }
        card.appendChild(actions);

        if (hasDetail) {
            var detail = el('div', 'ck-approval-detail');
            detail.hidden = true;
            var grid = el('div', 'ck-detail-grid');
            Object.keys(a.detail).forEach(function (key) {
                if (key === 'prompt' || key === 'error') return;
                var v = a.detail[key];
                if (v === null || v === undefined || v === '' || (Array.isArray(v) && !v.length)) return;
                if (typeof v === 'object') {
                    grid.appendChild(self_kv(key, JSON.stringify(v)));
                } else {
                    grid.appendChild(self_kv(key, String(v)));
                }
            });
            if (grid.childNodes.length) detail.appendChild(grid);
            if (a.detail && a.detail.prompt) {
                detail.appendChild(el('div', 'ck-detail-label', '任务内容'));
                detail.appendChild(el('pre', 'ck-detail-pre', a.detail.prompt));
            }
            if (a.detail && a.detail.error) {
                detail.appendChild(el('div', 'ck-detail-label', '错误'));
                detail.appendChild(el('pre', 'ck-detail-pre', a.detail.error));
            }
            card.appendChild(detail);
        }
        return card;
    };

    function self_kv(key, value) {
        var row = el('div', 'ck-detail-kv');
        row.appendChild(el('b', '', key));
        row.appendChild(el('span', '', value));
        return row;
    }

    CockpitApp.prototype.actBtn = function (label, act, a, cls) {
        var b = el('button', cls || 'ck-btn', label);
        b.type = 'button';
        b.dataset.act = act;
        b.dataset.kind = a.kind;
        b.dataset.id = String(a.id);
        return b;
    };

    CockpitApp.prototype.onApprovalAction = function (btn) {
        var self = this;
        var kind = btn.dataset.kind;
        var id = parseInt(btn.dataset.id, 10) || 0;
        var act = btn.dataset.act;
        if (id <= 0) return;

        if (act === 'reject' && btn.dataset.confirm !== '1') {
            btn.dataset.confirm = '1';
            btn.classList.add('is-confirm');
            btn.textContent = '确认拒绝？';
            if (btn._confirmTimer) clearTimeout(btn._confirmTimer);
            btn._confirmTimer = setTimeout(function () {
                btn.dataset.confirm = '0';
                btn.classList.remove('is-confirm');
                btn.textContent = '拒绝';
            }, 4000);
            return;
        }

        var request;
        if (kind === 'task' && act === 'approve') {
            request = apiPost(TASK_API + '/approve', { task_id: id });
        } else if (kind === 'task' && act === 'reject') {
            request = apiPost(TASK_API + '/reject', { task_id: id });
        } else if (kind === 'deliverable' && (act === 'approve' || act === 'draft')) {
            request = apiPost(DELIV_API + '/status', { deliverable_id: id, status: act === 'approve' ? 'approved' : 'draft' });
        } else {
            return;
        }

        btn.disabled = true;
        var old = btn.textContent;
        btn.textContent = '处理中…';
        request.then(function (res) {
            if (res && res.success) {
                notify(res.msg || (act === 'reject' || act === 'draft' ? '已处理' : '已批准'), 'success');
                self.load();
            } else {
                btn.disabled = false;
                btn.textContent = old;
                notify((res && res.msg) || '操作失败', 'error');
            }
        }).catch(function (err) {
            btn.disabled = false;
            btn.textContent = old;
            notify((err && err.message) || '操作失败（网络错误）', 'error');
        });
    };

    CockpitApp.prototype.renderFlows = function () {
        if (!this.$flowGroups) return;
        var self = this;
        var flows = this.filteredFlows();
        var filter = this.flowFilter;
        flows = flows.filter(function (f) {
            if (filter === 'active') return f.status === 'active';
            if (filter === 'running') return (f.running_count || 0) > 0;
            if (filter === 'failed') return (f.failed_24h || 0) > 0 || f.last_run_status === 'failed';
            if (filter === 'paused') return f.status === 'paused' || f.status === 'disabled' || f.status === 'draft';
            return true;
        });
        if (this.flowSearch) {
            flows = flows.filter(function (f) {
                return (String(f.name || '') + ' ' + String(f.project_name || '') + ' #' + f.flow_id).toLowerCase().indexOf(self.flowSearch) >= 0;
            });
        }

        if (this.$flowFilters) {
            Array.prototype.forEach.call(this.$flowFilters.querySelectorAll('.ck-chip'), function (c) {
                c.classList.toggle('is-active', (c.dataset.filter || 'all') === filter);
            });
        }

        clear(this.$flowGroups);
        if (!flows.length) {
            this.$flowGroups.appendChild(this.empty('🧩', '没有匹配的流程', '换个筛选条件或项目试试。'));
            return;
        }

        var groups = {};
        var order = [];
        flows.forEach(function (f) {
            var key = String(f.project_id);
            if (!groups[key]) {
                groups[key] = { project_id: f.project_id, name: f.project_name, flows: [] };
                order.push(key);
            }
            groups[key].flows.push(f);
        });

        order.forEach(function (key) {
            var g = groups[key];
            var box = el('section', 'ck-flow-group');
            var head = el('div', 'ck-flow-group-head');
            head.appendChild(el('span', 'ck-flow-group-name', (g.project_id ? '📁 ' : '🏢 ') + g.name));
            var counts = el('span', 'ck-flow-group-counts');
            var active = g.flows.filter(function (f) { return f.status === 'active'; }).length;
            var live = g.flows.reduce(function (n, f) { return n + (f.running_count || 0); }, 0);
            var fail = g.flows.reduce(function (n, f) { return n + (f.failed_24h || 0); }, 0);
            counts.appendChild(el('span', '', '流程 ' + g.flows.length));
            counts.appendChild(el('span', '', '启用 ' + active));
            counts.appendChild(el('span', '', '在跑 ' + live));
            counts.appendChild(el('span', '', '失败24h ' + fail));
            head.appendChild(counts);
            box.appendChild(head);

            var header = el('div', 'ck-flow-row is-head');
            ['流程', '运行', '在跑', '待批', '失败', '最近运行', '操作'].forEach(function (label, i) {
                var cell = el('span', '', label);
                if (i > 0 && i < 5) cell.className = 'ck-flow-num';
                if (i === 5) cell.className = 'ck-col-last';
                header.appendChild(cell);
            });
            box.appendChild(header);

            g.flows.forEach(function (f) {
                var row = el('div', 'ck-flow-row');
                row.dataset.flowId = String(f.flow_id);
                var name = el('div', 'ck-flow-name');
                name.appendChild(dot(flowTone(f)));
                name.appendChild(el('span', '', f.name || ('流程 #' + f.flow_id)));
                name.appendChild(statusPill(FLOW_STATUS[f.status] || f.status, f.status === 'active' ? 'ok' : (f.status === 'paused' ? 'warn' : 'info')));
                if (f.has_unresolved_vars) name.appendChild(statusPill('变量未补全', 'danger'));
                var metaBits = [(f.node_count || 0) + ' 节点'];
                if (f.deliverable_count) metaBits.push(f.deliverable_count + ' 产物');
                if (f.schedule) metaBits.push('⏱ ' + (f.schedule.trigger_expr || f.schedule.name || '已绑定'));
                name.appendChild(el('span', 'ck-flow-meta', metaBits.join(' · ')));
                row.appendChild(name);
                row.appendChild(el('span', 'ck-flow-num', String(f.run_count || 0)));
                row.appendChild(el('span', 'ck-flow-num' + (f.running_count > 0 ? ' live' : ''), String(f.running_count || 0)));
                row.appendChild(el('span', 'ck-flow-num' + (f.awaiting_count > 0 ? ' warn' : ''), String(f.awaiting_count || 0)));
                row.appendChild(el('span', 'ck-flow-num' + (f.failed_24h > 0 ? ' danger' : ''), String(f.failed_24h || 0)));
                row.appendChild(el('span', 'ck-col-last', f.last_run_at ? (fmtAgo(f.last_run_at) + (f.last_run_status ? ' · ' + (RUN_STATUS[f.last_run_status] || f.last_run_status) : '')) : '未运行'));
                var open = el('span', 'ck-flow-open');
                var a = el('a', 'ck-link', '打开 ↗');
                a.href = '/agent/frontend/flow?flow_id=' + encodeURIComponent(f.flow_id);
                a.target = '_blank';
                a.rel = 'noopener';
                a.addEventListener('click', function (e) { e.stopPropagation(); });
                open.appendChild(a);
                row.appendChild(open);
                box.appendChild(row);
            });
            self.$flowGroups.appendChild(box);
        });
    };

    CockpitApp.prototype.empty = function (icon, title, sub) {
        var box = el('div', 'ck-empty');
        box.appendChild(el('div', 'ck-empty-ico', icon));
        box.appendChild(el('div', '', title));
        if (sub) box.appendChild(el('div', '', sub));
        return box;
    };

    window.AgentCockpitModule = {
        mount: function (root) {
            if (!root || root.__agentCockpitMounted) return;
            root.__agentCockpitMounted = true;
            root.__agentCockpitApp = new CockpitApp(root);
        },
    };

    function boot() {
        document.querySelectorAll('[data-weline-load~="agentCockpit"]').forEach(function (el) {
            window.AgentCockpitModule.mount(el);
        });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
