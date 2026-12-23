/**
 * 通用智能体聊天页（Weline_Agent）
 *
 * 会话切换（服务端持久化）、角色/模型/项目切换、agent.chat_turn
 * 可恢复任务流式输出（复用 runtime_task SSE）。
 * 渲染层：安全 DOM markdown（不经 innerHTML 注入模型内容）。
 */
(function () {
    'use strict';

    const ACTIVE_TASK_KEY = 'weline.agent.chat.active_task';
    const CTX_KEY = 'weline.agent.chat.context_id';

    function getConfig() {
        const el = document.getElementById('agent-chat-config');
        if (!el) return null;
        try { return JSON.parse(el.textContent); } catch (e) { return null; }
    }

    function getContextId() {
        let id = localStorage.getItem(CTX_KEY);
        if (!id) {
            id = 'ctx_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 10);
            localStorage.setItem(CTX_KEY, id);
        }
        return id;
    }

    function apiPost(path, body) {
        return fetch(path, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(body || {}),
            credentials: 'same-origin',
        }).then(function (r) { return r.json(); });
    }

    function apiGet(path) {
        return fetch(path + (path.indexOf('?') >= 0 ? '&' : '?') + '_=' + Date.now(), {
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin',
        }).then(function (r) { return r.json(); });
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

    let runtimeApiPromise = null;
    function getRuntimeApi() {
        if (!runtimeApiPromise) {
            runtimeApiPromise = (async function () {
                let api = window.WelineApiModule || null;
                if (window.Weline && typeof window.Weline.load === 'function') {
                    api = await window.Weline.load('api');
                }
                if (!api || typeof api.resource !== 'function' || typeof api.createStream !== 'function') {
                    const diag = api
                        ? 'type=' + typeof api + ' resource=' + typeof api.resource + ' createStream=' + typeof api.createStream
                        : 'api=null';
                    throw new Error('runtime task api unavailable (' + diag + ')');
                }
                return api;
            })();
        }
        return runtimeApiPromise;
    }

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

    function normalizeTaskHandle(value) {
        const handle = value && typeof value === 'object' ? value : null;
        if (!handle || typeof handle.task_id !== 'string' || typeof handle.lease_id !== 'string'
            || typeof handle.stream_channel !== 'string'
            || handle.task_id === '' || handle.lease_id === '' || handle.stream_channel === '') {
            throw new Error('invalid task handle');
        }
        return {
            task_id: handle.task_id,
            lease_id: handle.lease_id,
            stream_channel: handle.stream_channel,
        };
    }

    /* ================= markdown → DOM（安全：模型内容不走 innerHTML） ================= */

    function el(tag, cls, text) {
        const node = document.createElement(tag);
        if (cls) node.className = cls;
        if (text != null) node.textContent = text;
        return node;
    }

    function safeUrl(url) {
        const u = String(url || '').trim();
        if (/^(https?:|mailto:|\/|#)/i.test(u) && !/^javascript:/i.test(u)) return u;
        return '';
    }

    // 图片 URL 白名单：data:image/（本地上传）、https?、blob:、站内路径
    function safeImgUrl(url) {
        const u = String(url || '').trim();
        if (/^(data:image\/[a-z0-9.+-]+;base64,|https?:|blob:|\/)/i.test(u)) return u;
        return '';
    }

    // 行内：`code` **bold** *italic* ~~del~~ ![img](url) [text](url)
    function appendInline(parent, text) {
        const re = /(`[^`\n]+`)|(\*\*[^*\n]+\*\*)|(\*[^*\n]+\*)|(~~[^~\n]+~~)|(!\[[^\]\n]*\]\([^)\n]+\))|(\[[^\]\n]+\]\([^)\n]+\))/g;
        let last = 0, m;
        while ((m = re.exec(text))) {
            if (m.index > last) parent.appendChild(document.createTextNode(text.slice(last, m.index)));
            const tok = m[0];
            if (tok[0] === '`') {
                parent.appendChild(el('code', null, tok.slice(1, -1)));
            } else if (tok.startsWith('**')) {
                const b = el('strong'); appendInline(b, tok.slice(2, -2)); parent.appendChild(b);
            } else if (tok[0] === '*') {
                const i = el('em'); appendInline(i, tok.slice(1, -1)); parent.appendChild(i);
            } else if (tok.startsWith('~~')) {
                const d = el('del'); appendInline(d, tok.slice(2, -2)); parent.appendChild(d);
            } else if (tok.startsWith('![')) {
                const im = /^!\[([^\]]*)\]\(([^)\n]+)\)$/.exec(tok);
                const iurl = im ? safeImgUrl(im[2]) : '';
                if (im && iurl) {
                    const img = document.createElement('img');
                    img.className = 'ac-md-img';
                    img.src = iurl;
                    img.alt = im[1] || '';
                    img.loading = 'lazy';
                    img.title = '点击查看大图';
                    parent.appendChild(img);
                } else {
                    parent.appendChild(document.createTextNode(tok));
                }
            } else {
                const mm = /^\[([^\]]+)\]\(([^)]+)\)$/.exec(tok);
                if (mm) {
                    const a = el('a', null, mm[1]);
                    const href = safeUrl(mm[2]);
                    if (href) { a.href = href; a.target = '_blank'; a.rel = 'noopener noreferrer'; }
                    else a.removeAttribute('href');
                    parent.appendChild(a);
                } else {
                    parent.appendChild(document.createTextNode(tok));
                }
            }
            last = m.index + tok.length;
        }
        if (last < text.length) parent.appendChild(document.createTextNode(text.slice(last)));
    }

    function appendCodeBlock(parent, code, lang) {
        const pre = el('pre');
        const head = el('div', 'ac-code-head');
        head.appendChild(el('span', null, lang || 'code'));
        const copy = el('button', 'ac-code-copy', 'copy');
        copy.type = 'button';
        copy.addEventListener('click', function () {
            const done = function () {
                copy.textContent = 'copied';
                setTimeout(function () { copy.textContent = 'copy'; }, 1200);
            };
            // BUG-31：剪贴板 API 拒绝（权限/非安全上下文）时此前静默吞掉——
            // 按钮纹丝不动用户以为哑弹。与消息复制同口径 prompt 兜底。
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(code).then(done).catch(function () { window.prompt('复制', code); });
            } else { window.prompt('复制', code); }
        });
        head.appendChild(copy);
        pre.appendChild(head);
        const codeEl = el('code');
        codeEl.textContent = code;
        pre.appendChild(codeEl);
        parent.appendChild(pre);
    }

    function isTableRow(line) { return /^\s*\|.*\|\s*$/.test(line); }
    function isTableSep(line) { return /^\s*\|?[\s:|-]+\|[\s:|-]*$/.test(line) && line.indexOf('-') >= 0; }

    function appendTable(parent, rows) {
        const table = el('table');
        const thead = el('thead'), tbody = el('tbody');
        rows.forEach(function (cells, i) {
            const tr = el('tr');
            cells.forEach(function (cell) {
                const td = el(i === 0 ? 'th' : 'td');
                appendInline(td, cell.trim());
                tr.appendChild(td);
            });
            (i === 0 ? thead : tbody).appendChild(tr);
        });
        table.appendChild(thead);
        if (tbody.childNodes.length) table.appendChild(tbody);
        parent.appendChild(table);
    }

    function splitTableRow(line) {
        return line.trim().replace(/^\||\|$/g, '').split('|').map(function (c) { return c.trim(); });
    }

    // 主入口：markdown 文本 → 追加到 container（返回是否有内容）
    function renderMarkdown(container, text) {
        const src = String(text == null ? '' : text);
        const lines = src.replace(/\r\n?/g, '\n').split('\n');
        let i = 0, listStack = null;

        const closeLists = function () {
            if (listStack) { while (listStack.firstChild) container.appendChild(listStack.firstChild); listStack = null; }
        };

        while (i < lines.length) {
            const line = lines[i];

            // BUG-298（2026-12-02 R179）：机器契约工件块【交接背景】【节点阻塞】
            // 折叠——这些块是节点间承上启下契约的机器通道产物（7 天 89 条实证全在
            // flow 会话），用户深链进 flow 会话看到满屏「需求理解/已完成工作清单/
            // 下游建议」内部措辞噪音墙，不是写给人看的。块整体收进 details 默认
            // 折叠，块体原文经 markdown 递归渲染保真（下游审计价值完整），复制
            // 动作不受影响（_rawContent 存原文）。块边界=行首独立标签行起始，
            // 至下一行首【…】标签行或文末；只认白名单两标签，其他【】用法不动。
            const artifact = /^【(交接背景|节点阻塞)】\s*$/.exec(line);
            if (artifact) {
                closeLists();
                const body = [];
                i++;
                while (i < lines.length && !/^【[^【】]+】\s*$/.test(lines[i])) { body.push(lines[i]); i++; }
                const det = el('details', 'ac-artifact');
                const sum = el('summary');
                sum.textContent = artifact[1] + '（机器工件 · 点击展开）';
                det.appendChild(sum);
                const bodyBox = el('div', 'ac-artifact-body');
                renderMarkdown(bodyBox, body.join('\n'));
                det.appendChild(bodyBox);
                container.appendChild(det);
                continue;
            }

            // fenced code
            const fence = /^```(\w*)\s*$/.exec(line);
            if (fence) {
                closeLists();
                const buf = [];
                i++;
                while (i < lines.length && !/^```\s*$/.test(lines[i])) { buf.push(lines[i]); i++; }
                i++; // skip closing fence (or EOF)
                appendCodeBlock(container, buf.join('\n'), fence[1]);
                continue;
            }

            // heading
            const h = /^(#{1,4})\s+(.*)$/.exec(line);
            if (h) {
                closeLists();
                const tag = 'h' + Math.min(h[1].length + 1, 4);
                const node = el(tag);
                appendInline(node, h[2]);
                container.appendChild(node);
                i++; continue;
            }

            // hr
            if (/^\s*(-{3,}|\*{3,}|_{3,})\s*$/.test(line)) {
                closeLists();
                container.appendChild(el('hr'));
                i++; continue;
            }

            // blockquote（连续 > 行合并为一个 blockquote）
            if (/^\s*>/.test(line)) {
                closeLists();
                const bq = el('blockquote');
                const buf = [];
                while (i < lines.length && /^\s*>/.test(lines[i])) {
                    buf.push(lines[i].replace(/^\s*>\s?/, ''));
                    i++;
                }
                appendInline(bq, buf.join('\n'));
                container.appendChild(bq);
                continue;
            }

            // table：当前行 + 下一行分隔行
            if (isTableRow(line) && i + 1 < lines.length && isTableSep(lines[i + 1])) {
                closeLists();
                const rows = [splitTableRow(line)];
                i += 2;
                while (i < lines.length && isTableRow(lines[i])) { rows.push(splitTableRow(lines[i])); i++; }
                appendTable(container, rows);
                continue;
            }

            // list
            const li = /^\s*([-*+]|\d+[.)])\s+(.*)$/.exec(line);
            if (li) {
                const ordered = /\d/.test(li[1]);
                if (!listStack || listStack.tagName !== (ordered ? 'OL' : 'UL')) {
                    closeLists();
                    listStack = el(ordered ? 'ol' : 'ul');
                }
                const item = el('li');
                appendInline(item, li[2]);
                listStack.appendChild(item);
                i++; continue;
            }

            // blank
            if (/^\s*$/.test(line)) {
                closeLists();
                i++; continue;
            }

            // paragraph：连续非空行合并（遇到块级起始停止）
            closeLists();
            const buf = [];
            while (i < lines.length) {
                const l = lines[i];
                if (/^\s*$/.test(l)) break;
                if (/^```/.test(l) || /^(#{1,4})\s/.test(l) || /^\s*>/.test(l)
                    || /^\s*(-{3,}|\*{3,}|_{3,})\s*$/.test(l)
                    || /^\s*([-*+]|\d+[.)])\s+/.test(l)
                    || (isTableRow(l) && i + 1 < lines.length && isTableSep(lines[i + 1]))) break;
                buf.push(l);
                i++;
            }
            const p = el('p');
            appendInline(p, buf.join('\n'));
            container.appendChild(p);
        }
        closeLists();
        return src.trim() !== '';
    }

    /* ================= 应用 ================= */

    const cfg = getConfig() || {};
    const I18N = cfg.i18n || {};
    const t = function (key, fallback) { return I18N[key] || fallback || key; };

    function AgentChatApp(root) {
        this.root = root;
        this.apiBase = cfg.apiBase || '/agent/api/v1/chat';
        this.roles = cfg.roles || [];
        // 全量角色（含项目私有）：applyRoleFilter 按当前项目过滤出 this.roles
        this.allRoles = this.roles.slice();
        this.agents = cfg.agents || [];
        this.models = cfg.models || [];
        this.projects = cfg.projects || [];

        this.$col = root.querySelector('#agentMessages .ac-col');
        this.$msgs = root.querySelector('#agentMessages');
        this.$welcome = root.querySelector('#agentWelcome');
        this.$input = root.querySelector('#agentInput');
        this.$send = root.querySelector('#agentSend');
        this.$stop = root.querySelector('#agentStop');
        this.$project = root.querySelector('#agentProjectSelect');
        this.$agent = root.querySelector('#agentAgentSelect');
        this.$role = root.querySelector('#agentRoleSelect');
        this.$model = root.querySelector('#agentModelSelect');
        this.$modelRefresh = root.querySelector('#agentModelRefresh');
        this.$badge = root.querySelector('#agentSessionBadge');
        if (this.$badge) {
            this.$badge.addEventListener('click', function () {
                var id = parseInt(this.sessionId, 10);
                if (!id) return;
                var text = String(id);
                var done = function () {
                    this.$badge.classList.add('copied');
                    var orig = this.$badge.dataset.origText || '';
                    if (!orig) { this.$badge.dataset.origText = this.$badge.textContent; orig = this.$badge.dataset.origText; }
                    this.$badge.textContent = t('copied', '已复制') + ' #' + id;
                    setTimeout(function () {
                        this.$badge.classList.remove('copied');
                        this.syncSessionBadge();
                        this.$badge.dataset.origText = '';
                    }.bind(this), 1200);
                }.bind(this);
                var legacyCopy = function () {
                    var ta = document.createElement('textarea');
                    ta.value = text;
                    ta.style.cssText = 'position:fixed;opacity:0';
                    document.body.appendChild(ta);
                    ta.select();
                    var ok = false;
                    try { ok = document.execCommand('copy'); } catch (e) {}
                    document.body.removeChild(ta);
                    if (ok) done();
                };
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    // 剪贴板 API 被拒（权限/非焦点/自动化浏览器）时降级 execCommand，不再静默吞
                    navigator.clipboard.writeText(text).then(done, legacyCopy);
                } else {
                    legacyCopy();
                }
            }.bind(this));
        }
        this.$sessionList = root.querySelector('#agentSessionList');
        this.$sessionFilter = root.querySelector('#agentSessionFilter');
        this.$archivedToggle = root.querySelector('#agentArchivedToggle');
        this._showArchived = false;
        this._sessionArchived = false;
        this.$newChat = root.querySelector('#agentNewChat');
        this.$chips = root.querySelector('#agentChips');
        this.$welcomeRole = root.querySelector('#agentWelcomeRole');
        // OPS 对齐 DOM
        this.$workModeChip = root.querySelector('#agentWorkModeChip');
        this.$workModeLabel = root.querySelector('#agentWorkModeLabel');
        this.$workModeMenu = root.querySelector('#agentWorkModeMenu');
        this.$workModeList = root.querySelector('#agentWorkModeList');
        this.$tierGroup = root.querySelector('#agentTierGroup');
        this.$sandboxChip = root.querySelector('#agentSandboxChip');
        this.$goalChip = root.querySelector('#agentGoalChip');
        this.$kbBtn = root.querySelector('#agentKbBtn');
        this.$kbMenu = root.querySelector('#agentKbMenu');
        this.$kbList = root.querySelector('#agentKbList');
        this.$kbClear = root.querySelector('#agentKbClear');
        this.$kbSave = root.querySelector('#agentKbSave');
        this.$attachBtn = root.querySelector('#agentAttachBtn');
        this.$fileInput = root.querySelector('#agentFileInput');
        this.$micBtn = root.querySelector('#agentMicBtn');
        this.$imgStrip = root.querySelector('#agentImageStrip');
        this.$todoPanel = root.querySelector('#agentTodoPanel');
        this.todos = [];
        this.$slashMenu = root.querySelector('#agentSlashMenu');
        this.$slashList = root.querySelector('#agentSlashList');
        this.$mentionMenu = root.querySelector('#agentMentionMenu');
        this.$mentionList = root.querySelector('#agentMentionList');
        this.$mentionHead = root.querySelector('#agentMentionHead');
        this.$mentionStrip = root.querySelector('#agentMentionStrip');

        this.sessionId = 0;
        this.sessionTitle = '';
        // 粘性滚动：用户上翻阅读时不再被流式 chunk 拽回底部
        this._stickBottom = true;
        this.roleId = this.roles.length ? this.roles[0].id : 0;
        this.roleCode = this.roles.length ? this.roles[0].code : '';
        this.agentCode = '';
        this.projectId = 0;
        this.modelCode = this.models.length ? this.models[0].code : '';
        this.sending = false;
        this.taskHandle = null;
        this.activeStream = null;
        this._turnOriginSid = 0; // 本回合发起时的会话（0=新会话态）
        this._turnSid = 0;       // agent_info/completed 解析出的回合会话
        this.activeMd = null;
        this.activeText = '';
        this._mdFrame = 0;
        this._resumeSessionId = 0;
        this._resumePlaceholder = null;

        // OPS 对齐状态
        this.workModes = [];
        this.workMode = '';          // '' = 跟随解析链（不显式覆盖）
        this.execTier = 'code';
        // 沙盒：sessionId=0 时 sandboxOn 是待应用到新会话的预设
        this.sandboxOn = true;
        this.sandboxManaged = 'session'; // session|project（项目会话锁定）
        this.sandboxRoot = '';
        // 目标循环（OPS goal_loop 对齐）：开启后多轮推进至「目标达成」/轮数上限
        try { this.goalLoop = localStorage.getItem('agent_goal_loop') === '1'; } catch (e) { this.goalLoop = false; }
        this.kbIds = [];
        this.pendingImages = [];     // [{name,url(dataURL)}]
        this.pendingMentions = [];   // [{type,id,code,role_id,project_id,label,delivery}]
        this._mentionTreeData = null;
        this._mentionTree = null;
        this._mentionExpanded = {};
        this._mentionExpandedInit = false;
        this._mentionStep = 'tree';  // tree | mode
        this._mentionModeTarget = null;
        this._mentionFiltered = [];
        this._mentionIndex = 0;
        this._mentionQuery = '';
        this._mentionStart = -1;
        this._mentionSearchToggled = {};  // 搜索态用户手动展开/收起覆盖
        this._slashIndex = 0;
        this._slashMatches = [];

        this.init();
    }

    AgentChatApp.prototype.init = function () {
        // BUG-267（2026-12-02 R154 立法）：触屏设备 placeholder 键盘隐喻误导——
        // 「Enter 发送 · Shift+Enter 换行」是桌面语义；移动端虚拟键盘 Enter 默认
        // 插入换行而非发送（发送靠右下 ▲ 钮），照抄桌面文案实质教用户错误心智。
        // coarse pointer 检测换触屏版文案；桌面端零变化。
        try {
            if (window.matchMedia && window.matchMedia('(pointer: coarse)').matches) {
                if (this.$input) {
                    this.$input.placeholder = '输入消息，点 ▲ 发送 · / 命令 · @ 提及';
                }
                // 欢迎卡 hint 行同族病灶：「Enter 发送·Shift+Enter 换行」桌面隐喻。
                // 欢迎卡是新手第一眼教材，误导成本比 placeholder 更高——
                // 触屏版重写为发送钮语义，桌面端零变化。
                var hint = this.root.querySelector('.ac-welcome .ac-hint');
                if (hint) {
                    hint.innerHTML = '<code>@</code> 呼出团队树派单 · 点 ▲ 发送消息';
                }
            }
        } catch (e) {}
        if (this.$project) {
            // 没有组织项目时也要有默认项：「个人会话（无项目）」兜底，select 永不空。
            if (!this.projects.length) {
                this.projects = [{ id: 0, name: '个人会话（无项目）', workdir: '', sandbox: 1 }];
            }
            this.fillSelect(this.$project, this.projects, 'name', 'id', 'projectId');
            this.projectId = parseInt(this.projectId, 10) || 0;
            this.decorateProjectOptions();
            this.$project.addEventListener('change', this.onProjectChange.bind(this));
        }
        if (this.$agent) {
            this.fillSelect(this.$agent, this.agents, 'name', 'code', 'agentCode');
            // 恢复上次选择的任务型智能体（localStorage）
            try {
                var savedAgent = localStorage.getItem('agent_chat_agent_code') || '';
                if (savedAgent && Array.prototype.some.call(this.$agent.options, function (o) { return o.value === savedAgent; })) {
                    this.$agent.value = savedAgent;
                    this.agentCode = savedAgent;
                }
            } catch (e) {}
            this.$agent.addEventListener('change', this.onAgentChange.bind(this));
        }
        this.applyRoleFilter();
        this.fillSelect(this.$model, this.models, 'name', 'code', 'modelCode');
        this.decorateModelOptions();
        this.onRoleChange();
        this.$role.addEventListener('change', this.onRoleChange.bind(this));
        this.$model.addEventListener('change', this.onModelChange.bind(this));
        this.initModelPicker();
        this.applyNewChatDefaults();
        this.initExecMode();
        this.initTreePickers();
        if (this.$modelRefresh) this.$modelRefresh.addEventListener('click', this.scanProviders.bind(this));
        this.$send.addEventListener('click', this.send.bind(this));
        this.$stop.addEventListener('click', this.stop.bind(this));
        this.$input.addEventListener('keydown', this.onKeydown.bind(this));
        this.$input.addEventListener('input', this.onInput.bind(this));
        // 剪贴板粘贴图片（截图 Ctrl+V）直接进入待发图片条
        this.$input.addEventListener('paste', this.onPasteImages.bind(this));
        // 拖拽图片到输入区 → 待发队列（dragover 必须 preventDefault 才能 drop）
        var selfDrop = this;
        var dropZone = this.root.querySelector('.ac-composer-wrap') || this.$msgs;
        if (dropZone) {
            ['dragover', 'drop'].forEach(function (type) {
                dropZone.addEventListener(type, function (e) {
                    e.preventDefault();
                    if (type === 'drop' && e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
                        selfDrop.ingestImageFiles(e.dataTransfer.files);
                    }
                });
            });
        }
        this.updateSendState();
        this.$newChat.addEventListener('click', this.newChat.bind(this));
        this.$sessionList.addEventListener('click', this.onSessionClick.bind(this));
        if (this.$sessionFilter) {
            this.$sessionFilter.addEventListener('input', this.onSessionFilterInput.bind(this));
        }
        if (this.$archivedToggle) {
            this.$archivedToggle.addEventListener('click', this.toggleArchivedView.bind(this));
        }
        this.$sessionList.addEventListener('click', this.onSessionOpsClick.bind(this));
        this.$sessionList.addEventListener('click', this.onGroupHeadClick.bind(this));
        // 消息区图片点击 → 灯箱
        if (this.$col) this.$col.addEventListener('click', this.onLightboxClick.bind(this));
        // 粘性滚动状态跟踪：距底 <80px 视为「在底部」；上翻时显示「回到底部」
        this.$jumpWrap = this.root.querySelector('#agentJumpWrap');
        this.$jumpBtn = this.root.querySelector('#agentJumpBottom');
        if (this.$jumpBtn) {
            this.$jumpBtn.addEventListener('click', this.scrollBottom.bind(this, true));
        }
        if (this.$msgs) {
            this.$msgs.addEventListener('scroll', function () {
                const el = this.$msgs;
                this._stickBottom = (el.scrollHeight - el.scrollTop - el.clientHeight) < 80;
                this.updateJumpBtn();
            }.bind(this), { passive: true });
        }
        // OPS 对齐绑定
        if (this.$workModeChip) this.$workModeChip.addEventListener('click', this.toggleWorkModeMenu.bind(this));
        if (this.$workModeMenu) this.$workModeMenu.addEventListener('click', this.onWorkModePick.bind(this));
        if (this.$tierGroup) this.$tierGroup.addEventListener('click', this.onTierPick.bind(this));
        if (this.$sandboxChip) this.$sandboxChip.addEventListener('click', this.onSandboxToggle.bind(this));
        if (this.$goalChip) this.$goalChip.addEventListener('click', this.onGoalToggle.bind(this));
        if (this.$kbBtn) this.$kbBtn.addEventListener('click', this.toggleKbMenu.bind(this));
        if (this.$kbSave) this.$kbSave.addEventListener('click', this.saveKbBinding.bind(this));
        if (this.$kbClear) this.$kbClear.addEventListener('click', this.clearKbBinding.bind(this));
        this.$projectBtn = this.root.querySelector('#agentProjectBtn');
        this.$projectModal = this.root.querySelector('#agentProjectModal');
        this.$projectBody = this.root.querySelector('#agentProjectBody');
        this.$projectClose = this.root.querySelector('#agentProjectClose');
        this.$projectMask = this.root.querySelector('#agentProjectMask');
        this.projectApiBase = '/agent/api/v1/project';
        if (this.$projectBtn) this.$projectBtn.addEventListener('click', this.openProjectModal.bind(this));
        if (this.$projectClose) this.$projectClose.addEventListener('click', this.closeProjectModal.bind(this));
        if (this.$projectMask) this.$projectMask.addEventListener('click', this.closeProjectModal.bind(this));
        // 切换模型·上下文超限弹窗（OPS #ctx-modal 对齐）
        this.$ctxModal = this.root.querySelector('#agentCtxModal');
        this.$ctxInfo = this.root.querySelector('#agentCtxInfo');
        this.$ctxErr = this.root.querySelector('#agentCtxErr');
        this.$ctxCancel = this.root.querySelector('#agentCtxCancel');
        this.$ctxAnyway = this.root.querySelector('#agentCtxAnyway');
        this.$ctxCompact = this.root.querySelector('#agentCtxCompact');
        this.$ctxClose = this.root.querySelector('#agentCtxClose');
        this._ctxInfo = null;
        this._ctxResolver = null;
        if (this.$ctxCancel) this.$ctxCancel.addEventListener('click', function () { this.closeCtxModal(false); }.bind(this));
        if (this.$ctxAnyway) this.$ctxAnyway.addEventListener('click', function () { this.closeCtxModal(true); }.bind(this));
        if (this.$ctxClose) this.$ctxClose.addEventListener('click', function () { this.closeCtxModal(false); }.bind(this));
        var ctxMask = this.$ctxModal ? this.$ctxModal.querySelector('[data-ctx-close]') : null;
        if (ctxMask) ctxMask.addEventListener('click', function () { this.closeCtxModal(false); }.bind(this));
        if (this.$ctxCompact) this.$ctxCompact.addEventListener('click', this.onCtxCompactClick.bind(this));
        // 自定义模型设置弹窗（入口=模型选择器旁齿轮；落库与 Ai 后台同源）
        this.$cmModal = this.root.querySelector('#agentCustomModelModal');
        this.$cmMask = this.root.querySelector('#agentCustomModelMask');
        this.$cmClose = this.root.querySelector('#agentCustomModelClose');
        this.$cmCancel = this.root.querySelector('#agentCustomModelCancel');
        this.$cmForm = this.root.querySelector('#agentCustomModelForm');
        const cmEntry = this.root.querySelector('#agentModelSettings');
        if (cmEntry) cmEntry.addEventListener('click', this.openCustomModelModal.bind(this));
        if (this.$cmMask) this.$cmMask.addEventListener('click', this.closeCustomModelModal.bind(this));
        if (this.$cmClose) this.$cmClose.addEventListener('click', this.closeCustomModelModal.bind(this));
        if (this.$cmCancel) this.$cmCancel.addEventListener('click', this.closeCustomModelModal.bind(this));
        if (this.$cmForm) this.$cmForm.addEventListener('submit', function (e) { e.preventDefault(); this.saveCustomModel(); }.bind(this));
        var cmTabs = this.root.querySelector('#agentCustomModelTabs');
        if (cmTabs) cmTabs.addEventListener('click', function (e) {
            var tab = e.target.closest ? e.target.closest('.ac-cm-tab') : null;
            if (tab && tab.dataset.cmtab) this.switchCustomModelTab(tab.dataset.cmtab);
        }.bind(this));
        // 会话来源条：返回上游流程页并定位节点
        const originLink = this.root.querySelector('#agentSessionOriginLink');
        if (originLink) originLink.addEventListener('click', function () {
            const o = this._origin;
            if (!o || !o.flow_id) return;
            let url = '/agent/frontend/flow?flow_id=' + encodeURIComponent(o.flow_id);
            if (o.node_key) url += '&node_key=' + encodeURIComponent(o.node_key);
            window.location.href = url;
        }.bind(this));
        // Enter 隐式提交会被聊天页全局快捷键拦截：表单内捕获阶段先处理，阻止冒泡
        if (this.$cmForm) this.$cmForm.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter' || !e.target || e.target.tagName !== 'INPUT') return;
            e.preventDefault();
            e.stopPropagation();
            this.saveCustomModel();
        }.bind(this), true);
        if (this.$attachBtn) this.$attachBtn.addEventListener('click', this.pickImages.bind(this));
        if (this.$fileInput) this.$fileInput.addEventListener('change', this.onFilesPicked.bind(this));
        // 语音输入：仅浏览器支持 Web Speech API 时显示麦克风按钮（参照 OPS bindVoice）
        if (this.$micBtn) {
            if (window.SpeechRecognition || window.webkitSpeechRecognition) {
                this.$micBtn.hidden = false;
            }
            this.$micBtn.addEventListener('click', this.toggleVoiceInput.bind(this));
        }
        this._voiceRec = null;
        this._voiceBase = '';
        if (this.$slashMenu) this.$slashMenu.addEventListener('click', this.onSlashPick.bind(this));
        if (this.$mentionMenu) this.$mentionMenu.addEventListener('click', this.onMentionPick.bind(this));
        if (this.$mentionStrip) this.$mentionStrip.addEventListener('click', this.onMentionStripClick.bind(this));
        document.addEventListener('click', this.onDocClick.bind(this));
        this.$tasksBtn = this.root.querySelector('#agentTasksBtn');
        this.$tasksPanel = this.root.querySelector('#agentTasksPanel');
        this.$tasksList = this.root.querySelector('#agentTasksList');
        this.$tasksCount = this.root.querySelector('#agentTasksCount');
        this.$tasksRefresh = this.root.querySelector('#agentTasksRefresh');
        this.$tasksScope = this.root.querySelector('#agentTasksScope');
        this.taskApiBase = '/agent/api/v1/task';
        this._tasksTimer = null;
        // 任务面板作用域：session=本会话（默认，发起或执行）, project=本项目全部
        this.tasksScope = 'session';
        if (this.$tasksBtn) {
            this.$tasksBtn.addEventListener('click', this.toggleTasksPanel.bind(this));
        }
        if (this.$tasksRefresh) {
            this.$tasksRefresh.addEventListener('click', this.loadTasks.bind(this));
        }
        if (this.$tasksScope) {
            this.$tasksScope.addEventListener('click', function () {
                selfTasks.tasksScope = selfTasks.tasksScope === 'session' ? 'project' : 'session';
                selfTasks.renderTasksScope();
                selfTasks.loadTasksBadge();
                if (selfTasks.$tasksPanel && !selfTasks.$tasksPanel.hidden) {
                    selfTasks.loadTasks();
                }
            });
        }
        if (this.$tasksList) {
            this.$tasksList.addEventListener('click', this.onTaskAction.bind(this));
        }
        // 任务面板：Esc 收起 + 窗口尺寸变化时重定位（顶栏换行高度不定）
        var selfTasks = this;
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && selfTasks.$tasksPanel && !selfTasks.$tasksPanel.hidden) {
                selfTasks.$tasksPanel.hidden = true;
                if (selfTasks._tasksTimer) { clearInterval(selfTasks._tasksTimer); selfTasks._tasksTimer = null; }
            }
        });
        window.addEventListener('resize', function () {
            if (selfTasks.$tasksPanel && !selfTasks.$tasksPanel.hidden) selfTasks.positionTasksPanel();
        });
        // 协作动态面板 + 会话消息增量轮询（@派单回流/队列结果实时可见）
        this.$collabBtn = this.root.querySelector('#agentCollabBtn');
        this.$collabPanel = this.root.querySelector('#agentCollabPanel');
        this.$collabList = this.root.querySelector('#agentCollabList');
        this.$collabRefresh = this.root.querySelector('#agentCollabRefresh');
        this._lastMsgId = 0;
        this._pollTimer = null;
        this._collabTimer = null;
        if (this.$collabBtn) {
            this.$collabBtn.addEventListener('click', this.toggleCollabPanel.bind(this));
        }
        if (this.$collabRefresh) {
            this.$collabRefresh.addEventListener('click', this.loadCollab.bind(this));
        }
        if (this.$collabList) {
            this.$collabList.addEventListener('click', this.onCollabItemClick.bind(this));
        }
        var selfCollab = this;
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && selfCollab.$collabPanel && !selfCollab.$collabPanel.hidden) {
                selfCollab.$collabPanel.hidden = true;
                if (selfCollab._collabTimer) { clearInterval(selfCollab._collabTimer); selfCollab._collabTimer = null; }
            }
        });
        window.addEventListener('resize', function () {
            if (selfCollab.$collabPanel && !selfCollab.$collabPanel.hidden) selfCollab.positionCollabPanel();
        });
        // 产物管理面板：本会话/全部产出召回 + 搜索 + 行内格式预览
        this.$dlvBtn = this.root.querySelector('#agentDlvBtn');
        this.$dlvCount = this.root.querySelector('#agentDlvCount');
        this.$dlvPanel = this.root.querySelector('#agentDlvPanel');
        this.$dlvList = this.root.querySelector('#agentDlvList');
        this.$dlvQ = this.root.querySelector('#agentDlvQ');
        this.$dlvScope = this.root.querySelector('#agentDlvScope');
        this.$dlvRefresh = this.root.querySelector('#agentDlvRefresh');
        this.dlvApiBase = '/agent/api/v1/deliverable';
        this._dlvScopeAll = false;   // false=本会话（无会话时自动全部），true=全部
        this._dlvTimer = null;
        var selfDlv = this;
        if (this.$dlvBtn) {
            this.$dlvBtn.addEventListener('click', this.toggleDlvPanel.bind(this));
        }
        if (this.$dlvRefresh) {
            this.$dlvRefresh.addEventListener('click', function () { selfDlv.loadDlv(); });
        }
        if (this.$dlvQ) {
            this.$dlvQ.addEventListener('input', function () {
                if (selfDlv._dlvTimer) clearTimeout(selfDlv._dlvTimer);
                selfDlv._dlvTimer = setTimeout(function () { selfDlv.loadDlv(); }, 350);
            });
        }
        if (this.$dlvScope) {
            this.$dlvScope.addEventListener('click', function () {
                selfDlv._dlvScopeAll = !selfDlv._dlvScopeAll;
                selfDlv.syncDlvScopeBtn();
                selfDlv.loadDlv();
            });
        }
        if (this.$dlvList) {
            this.$dlvList.addEventListener('click', this.onDlvItemClick.bind(this));
        }
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && selfDlv.$dlvPanel && !selfDlv.$dlvPanel.hidden) {
                selfDlv.closeDlvPanel();
            }
        });
        window.addEventListener('resize', function () {
            if (selfDlv.$dlvPanel && !selfDlv.$dlvPanel.hidden) selfDlv.positionDlvPanel();
        });
        if (this.$chips) {
            this.$chips.addEventListener('click', this.onChipClick.bind(this));
        }
        this.renderWelcomeRole();
        this.renderChips();
        // 状态图例点击筛选（BUG-07）：点中即只看该状态会话，再点取消
        try {
            var legend = document.getElementById('agentSessionLegend');
            if (legend) {
                var selfLegend = this;
                legend.addEventListener('click', function (ev) {
                    var sp2 = ev.target.closest('span[data-dot]');
                    if (!sp2) return;
                    var dot = sp2.getAttribute('data-dot');
                    selfLegend._dotFilter = (selfLegend._dotFilter === dot) ? '' : dot;
                    legend.querySelectorAll('span[data-dot]').forEach(function (x) {
                        x.classList.toggle('on', x.getAttribute('data-dot') === selfLegend._dotFilter);
                    });
                    if (selfLegend._sessions) selfLegend.renderSessionGroups(selfLegend._sessions);
                });
            }
        } catch (eLegend) {}
        this.loadSessions();
        // 会话状态点静默刷新：后台回合（切走会话/其他标签页发起）的
        // activity_status 变化不触发全量重渲染——仅原地更新色点元素
        var selfDots = this;
        this._dotTimer = setInterval(function () {
            if (document.hidden) return;
            selfDots.refreshSessionDots();
        }, 20000);
        document.addEventListener('visibilitychange', function () {
            if (!document.hidden) selfDots.refreshSessionDots();
        });
        // 深链：?session=<id> 直接打开指定会话（流程画布抽屉「在会话工作台打开」等入口）
        try {
            var sp = new URLSearchParams(window.location.search);
            var deepSid = parseInt(sp.get('session') || '0', 10);
            if (deepSid > 0) this.openSession(deepSid);
            // 深链：?agent=<code> 预选任务型智能体（如网站后台「在智能体中打开」入口）
            var deepAgent = (sp.get('agent') || '').trim();
            if (deepAgent && this.$agent) {
                var matched = Array.prototype.some.call(this.$agent.options, function (o) { return o.value === deepAgent; });
                if (matched) {
                    this.$agent.value = deepAgent;
                    this.onAgentChange();
                }
            }
        } catch (e) {}
        this.renderTasksScope();
        this.loadTasksBadge();
        this.loadDlvBadge();
        this.loadWorkModes();
        this.syncSandboxChip();
        this.syncGoalChip();
        this.tryResumeActiveTask();
        // 初始化期间的 onRoleChange 不应触发「跟随会话」；之后的选择变化才生效
        this._selectionReady = true;
    };

    AgentChatApp.prototype.fillSelect = function (sel, items, labelKey, ...valueKeys) {
        sel.innerHTML = '';
        items.forEach(function (item) {
            const opt = document.createElement('option');
            opt.value = item[valueKeys[0]];
            opt.textContent = item[labelKey] || item[valueKeys[0]];
            if (item.is_default) opt.selected = true;
            sel.appendChild(opt);
        });
        if (valueKeys.length > 1) {
            this[valueKeys[1]] = sel.value;
        }
    };

    /* 模型树形选择器（WelineModelPicker）：接管 #agentModelSelect 展示，
       选中回写 select.value 并派发 change → 走既有 onModelChange 守卫链。
       页面内嵌目录仅 100 条，懒加载 /chat/models 全量（本地聚合可达数百）。 */
    AgentChatApp.prototype.initModelPicker = function () {
        if (!this.$model || !window.WelineModelPicker) return;
        var self = this;
        this.modelPicker = WelineModelPicker.attach(this.$model, {
            models: this.models,
            placeholder: '选择模型',
        });
        WelineModelPicker.fetchModels().then(function (list) {
            if (!list || !list.length) return;
            self.models = list;
            var prev = self.modelCode || self.$model.value || '';
            self.fillSelect(self.$model, self.models, 'name', 'code', 'modelCode');
            self.decorateModelOptions();
            var still = self.models.some(function (m) { return m && m.code === prev; });
            if (still && prev) {
                self.$model.value = prev;
                self.modelCode = prev;
            } else if (prev === '') {
                self.modelCode = self.$model.value;
            }
            if (self.modelPicker) self.modelPicker.refresh(self.models);
            // 全量模型到位后再落一次新会话默认值（首屏 100 条可能不含 auto/free）；
            // 已打开会话或用户手动选过模型时不动。
            if (!self.sessionId && !self._modelUserPicked) self.applyNewChatDefaults();
        });
    };

    /* ---------- 模型设置：自定义模型（入口=模型选择器旁齿轮，落库与 Ai 后台同源） ---------- */
    AgentChatApp.prototype.openCustomModelModal = function () {
        var modal = this.root.querySelector('#agentCustomModelModal');
        if (!modal) return;
        var err = this.root.querySelector('#agentCustomModelErr');
        if (err) { err.textContent = ''; err.hidden = true; }
        var form = this.root.querySelector('#agentCustomModelForm');
        if (form) form.reset();
        this._cmEditingCode = '';
        var key = this.root.querySelector('#agentCustomModelKey');
        if (key) key.placeholder = 'sk-…';
        var title = this.root.querySelector('#agentCustomModelFormTitle');
        if (title) title.textContent = '添加模型';
        var save = this.root.querySelector('#agentCustomModelSave');
        if (save) save.textContent = '保存并选择';
        modal.hidden = false;
        this.switchCustomModelTab('list');
        var name = this.root.querySelector('#agentCustomModelName');
        if (name) name.focus();
        if (!this._cmEscBound) {
            this._cmEscBound = true;
            document.addEventListener('keydown', function (e) {
                if (e.key !== 'Escape') return;
                var m = this.root.querySelector('#agentCustomModelModal');
                if (m && !m.hidden) {
                    e.stopPropagation();
                    this.closeCustomModelModal();
                }
            }.bind(this), true);
        }
    };

    /* Tab 切换：list=管理已配置模型；new=新增/编辑表单 */
    AgentChatApp.prototype.switchCustomModelTab = function (name) {
        var root = this.root;
        Array.prototype.forEach.call(root.querySelectorAll('#agentCustomModelTabs .ac-cm-tab'), function (t) {
            t.classList.toggle('active', t.dataset.cmtab === name);
        });
        Array.prototype.forEach.call(root.querySelectorAll('#agentCustomModelModal .ac-cm-pane'), function (p) {
            p.hidden = p.dataset.cmpane !== name;
        });
        if (name === 'list') this.loadCustomModels();
    };

    /* 管理已配置的自定义模型：列表 + 编辑 + 二次确认删除（记录在用户自定义配置里） */
    AgentChatApp.prototype.loadCustomModels = function () {
        var self = this;
        var list = this.root.querySelector('#agentCustomModelList');
        if (!list) return;
        apiGet(this.apiBase + '/custom-models').then(function (res) {
            var models = (res && res.data && res.data.models) || [];
            self._cmModels = models;
            list.innerHTML = '';
            if (!models.length) {
                var empty = document.createElement('div');
                empty.className = 'ac-cm-empty';
                empty.textContent = '还没有自定义模型，切到「新增 / 编辑」添加。';
                list.appendChild(empty);
                return;
            }
            models.forEach(function (m) {
                var row = document.createElement('div');
                row.className = 'ac-cm-item';
                var main = document.createElement('div');
                main.className = 'ac-cm-item-main';
                var n = document.createElement('span');
                n.className = 'ac-cm-item-name';
                n.textContent = m.name || m.model_code;
                var u = document.createElement('span');
                u.className = 'ac-cm-item-url';
                u.textContent = (m.model_code || '') + (m.base_url ? ' · ' + m.base_url : '');
                main.appendChild(n);
                main.appendChild(u);
                row.appendChild(main);
                if (parseInt(m.is_active, 10) !== 1) {
                    var off = document.createElement('span');
                    off.className = 'ac-cm-badge off';
                    off.textContent = '已移除';
                    row.appendChild(off);
                }
                var acts = document.createElement('div');
                acts.className = 'ac-cm-item-actions';
                var edit = document.createElement('button');
                edit.type = 'button';
                edit.textContent = '编辑';
                edit.addEventListener('click', function () { self.editCustomModel(m); });
                acts.appendChild(edit);
                var del = document.createElement('button');
                del.type = 'button';
                del.className = 'ac-cm-del';
                del.textContent = '删除';
                del.addEventListener('click', function () {
                    if (del.dataset.armed !== '1') {
                        del.dataset.armed = '1';
                        del.textContent = '确认删除?';
                        window.setTimeout(function () {
                            if (del.dataset.armed === '1') { del.dataset.armed = ''; del.textContent = '删除'; }
                        }, 3000);
                        return;
                    }
                    self.removeCustomModel(m.model_code, del);
                });
                acts.appendChild(del);
                row.appendChild(acts);
                list.appendChild(row);
            });
        }).catch(function () {});
    };

    AgentChatApp.prototype.editCustomModel = function (m) {
        this._cmEditingCode = m.model_code || '';
        var setVal = function (id, v) { var el = this.root.querySelector(id); if (el) el.value = v || ''; }.bind(this);
        setVal('#agentCustomModelName', m.name || '');
        setVal('#agentCustomModelCode', m.model_code || '');
        setVal('#agentCustomModelBase', m.base_url || '');
        var key = this.root.querySelector('#agentCustomModelKey');
        if (key) { key.value = ''; key.placeholder = '留空则保持原 Key 不变'; }
        var title = this.root.querySelector('#agentCustomModelFormTitle');
        if (title) title.textContent = '编辑模型 · ' + (m.name || m.model_code);
        var save = this.root.querySelector('#agentCustomModelSave');
        if (save) save.textContent = '保存修改';
        this.switchCustomModelTab('new');
        var name = this.root.querySelector('#agentCustomModelName');
        if (name) name.focus();
    };

    AgentChatApp.prototype.removeCustomModel = function (code, btn) {
        var self = this;
        if (btn) { btn.disabled = true; btn.textContent = '移除中…'; }
        apiPost(this.apiBase + '/custom-model-remove', { model_code: code }).then(function (res) {
            if (res && res.success) {
                self.loadCustomModels();
                WelineModelPicker.fetchModels().then(function (list) {
                    if (list && list.length) {
                        self.models = list;
                        self.fillSelect(self.$model, list, 'name', 'code', 'modelCode');
                        self.decorateModelOptions();
                        if (self.modelPicker) self.modelPicker.refresh(list);
                    }
                });
            } else if (btn) {
                btn.disabled = false;
                btn.dataset.armed = '';
                btn.textContent = (res && res.msg) || '移除失败';
            }
        }).catch(function () {
            if (btn) { btn.disabled = false; btn.textContent = '移除失败'; }
        });
    };

    AgentChatApp.prototype.closeCustomModelModal = function () {
        var modal = this.root.querySelector('#agentCustomModelModal');
        if (modal) modal.hidden = true;
    };

    AgentChatApp.prototype.saveCustomModel = function () {
        var self = this;
        var val = function (id) { var el = self.root.querySelector(id); return el ? String(el.value || '') : ''; };
        var name = val('#agentCustomModelName').trim();
        var code = val('#agentCustomModelCode').trim();
        var base = val('#agentCustomModelBase').trim();
        var key = val('#agentCustomModelKey');
        var err = this.root.querySelector('#agentCustomModelErr');
        var btn = this.root.querySelector('#agentCustomModelSave');
        var showErr = function (msg) { if (err) { err.textContent = msg; err.hidden = false; } };
        if (!name || !code || !base) { showErr('请填写名称、模型代码与接口地址'); return; }
        if (btn) { btn.disabled = true; btn.dataset.label = btn.textContent; btn.textContent = '保存中…'; }
        apiPost(this.apiBase + '/custom-model', { name: name, model_code: code, base_url: base, api_key: key })
            .then(function (res) {
                if (!res || !res.success) { showErr((res && res.msg) || '保存失败'); return null; }
                return WelineModelPicker.fetchModels().then(function (list) {
                    if (list && list.length) {
                        self.models = list;
                        self.fillSelect(self.$model, list, 'name', 'code', 'modelCode');
                        self.decorateModelOptions();
                        if (self.modelPicker) self.modelPicker.refresh(list);
                    }
                    self.applyModel((res.data && res.data.model_code) || code);
                    self.closeCustomModelModal();
                    return true;
                });
            })
            .catch(function (e) { showErr(String((e && e.message) || e)); })
            .then(function () { if (btn) { btn.disabled = false; if (btn.dataset.label) btn.textContent = btn.dataset.label; } });
    };

    /* ---------- 角色 / 项目树形搜索选择器（WelineTreeSelect，OPS 对齐） ----------
       角色按 parent_role_id 组织树展示（父角色可选且带下级）；项目为扁平列表。
       选中回写 select.value + change → 走既有 onRoleChange/onProjectChange。 */
    AgentChatApp.prototype.initTreePickers = function () {
        if (!window.WelineTreeSelect) return;
        if (this.$role) {
            this.rolePicker = WelineTreeSelect.attach(this.$role, {
                nodes: this.buildRoleTreeNodes(),
                placeholder: '选择角色',
                searchPlaceholder: '搜索角色（名称 / code）…',
            });
        }
        if (this.$project) {
            this.projectPicker = WelineTreeSelect.attach(this.$project, {
                nodes: this.buildProjectNodes(),
                placeholder: '选择项目',
                searchPlaceholder: '搜索项目（名称 / workdir）…',
            });
        }
        if (this.$agent) {
            this.agentPicker = WelineTreeSelect.attach(this.$agent, {
                nodes: this.buildAgentNodes(),
                placeholder: '选择智能体',
                searchPlaceholder: '搜索智能体（名称 / code / 模块）…',
            });
        }
    };

    /* 任务型智能体节点：默认跟随角色置顶；其余按 module 分组（无模块平铺）。
       与角色/项目/模型选择器同组件同视觉——修复智能体下拉裸奔原生样式的不一致 */
    AgentChatApp.prototype.buildAgentNodes = function () {
        var nodes = [];
        (this.agents || []).forEach(function (a) {
            // data 由模板组装：name 已带「 · 模块」后缀——入分组后标签剥掉后缀防冗余
            var label = a.name || a.code || '';
            if (a.module && label.slice(-(a.module.length + 3)) === ' · ' + a.module) {
                label = label.slice(0, -(a.module.length + 3));
            }
            nodes.push({
                value: String(a.code != null ? a.code : ''),
                label: label,
                sub: a.description ? String(a.description).slice(0, 40) : (a.code || ''),
                search: label + ' ' + (a.code || '') + ' ' + (a.module || ''),
                _module: a.module || '',
            });
        });
        // 按 module 分组：无模块的（含默认项）保持顶层，有模块的归入分组节点
        var top = [];
        var groups = {};
        var order = [];
        nodes.forEach(function (n) {
            var m = n._module;
            if (!m) { top.push(n); return; }
            if (!groups[m]) { groups[m] = []; order.push(m); }
            groups[m].push(n);
        });
        order.sort();
        order.forEach(function (m) {
            var kids = groups[m];
            kids.forEach(function (k) { delete k._module; });
            top.push({ label: m, count: kids.length, children: kids });
        });
        return top;
    };

    AgentChatApp.prototype.buildRoleTreeNodes = function () {
        var roles = this.roles || [];
        var byId = {};
        var placed = {};
        roles.forEach(function (r) {
            var id = parseInt(r.role_id != null ? r.role_id : r.id, 10);
            if (id > 0) byId[id] = r;
        });
        function rid(r) { return parseInt(r.role_id != null ? r.role_id : r.id, 10); }
        function siblingSort(a, b) {
            return (parseInt(b.is_default, 10) || 0) - (parseInt(a.is_default, 10) || 0)
                || String(a.name || '').localeCompare(String(b.name || ''));
        }
        function leafOf(r) {
            return {
                value: String(rid(r)),
                label: r.name || r.code || ('#' + rid(r)),
                sub: r.code || r.role_code || '',
                search: (r.name || '') + ' ' + (r.code || '') + ' ' + (r.role_code || ''),
            };
        }
        function build(r, guard) {
            var node = leafOf(r);
            if (guard[rid(r)]) return node;
            guard[rid(r)] = 1;
            var pid = rid(r);
            var kids = roles.filter(function (c) {
                return parseInt(c.parent_role_id, 10) === pid && rid(c) !== pid;
            }).sort(siblingSort);
            if (kids.length) {
                node.children = kids.map(function (c) { return build(c, guard); });
            }
            return node;
        }
        var roots = roles.filter(function (r) {
            var pid = parseInt(r.parent_role_id, 10) || 0;
            return pid <= 0 || !byId[pid];
        }).sort(siblingSort);
        var guard = {};
        var out = roots.map(function (r) { return build(r, guard); });
        // 孤儿/成环兜底：未被挂上的角色追加为根，保证全部可选
        roles.forEach(function (r) {
            if (!guard[rid(r)]) out.push(build(r, guard));
        });
        return out;
    };

    AgentChatApp.prototype.buildProjectNodes = function () {
        return (this.projects || []).slice()
            .sort(function (a, b) { return (parseInt(a.id, 10) || 0) - (parseInt(b.id, 10) || 0); })
            .map(function (p) {
                var pid = parseInt(p.id, 10) || 0;
                var subs = [];
                if (p.workdir) subs.push(p.workdir);
                if (pid > 0 && p.sandbox === 0) subs.push('沙盒关');
                return {
                    value: String(pid),
                    label: p.name || ('#' + pid),
                    sub: subs.join(' · '),
                    search: (p.name || '') + ' ' + (p.workdir || ''),
                };
            });
    };

    /* 模型下拉追加上下文窗口标注（ctx_label 由后端 ModelContextService 解析） */
    AgentChatApp.prototype.decorateModelOptions = function () {
        if (!this.$model) return;
        const labels = {};
        (this.models || []).forEach(function (m) {
            if (m && m.code && m.ctx_label) labels[m.code] = m.ctx_auto ? '自动' : m.ctx_label;
        });
        Array.prototype.forEach.call(this.$model.options, function (opt) {
            const base = opt.textContent.replace(/\s*·\s*\d+(?:\.\d+)?[KM]$/, '');
            const ctx = labels[opt.value];
            opt.textContent = ctx ? base + ' · ' + ctx : base;
        });
    };

    AgentChatApp.prototype.renderWelcomeRole = function () {
        if (!this.$welcomeRole) return;
        this.$welcomeRole.innerHTML = '';
        const r = this.roles.find(function (x) { return String(x.id) === String(this.roleId); }.bind(this))
            || this.roles[0];
        this.$welcomeRole.appendChild(document.createTextNode('当前角色：'));
        const b = el('b', null, r ? r.name : '—');
        this.$welcomeRole.appendChild(b);
    };

    /* BUG-25：welcome 建议 chips 上下文化——硬编码「分析一下这个项目的架构」
       在个人会话（无项目）里是语义错误的引导。按 projectId 分语境播种：
       个人会话=平台能力/团队可视面；项目会话=本项目任务/派单/产物。
       幂等：clearMessages 复位 welcome 时重播种（项目切换后 chips 不串语境） */
    AgentChatApp.prototype.contextualChips = function () {
        const pid = parseInt(this.projectId, 10) || 0;
        if (pid > 0) {
            const pname = this.projectNameOf(pid);
            return [
                '这个项目最近有哪些任务在执行？状态如何',
                '汇总一下「' + pname + '」最近产出的交付物',
                '帮我分析一下这个项目的架构和分工',
            ];
        }
        return [
            '介绍一下你能做什么',
            '团队平台里现在有哪些项目和角色？',
            '查看最近的运行状态',
        ];
    };

    AgentChatApp.prototype.renderChips = function () {
        if (!this.$chips) return;
        this.$chips.innerHTML = '';
        const prompts = this.contextualChips();
        prompts.forEach(function (p) {
            const chip = el('button', 'ac-chip', p);
            chip.type = 'button';
            chip.dataset.prompt = p;
            this.$chips.appendChild(chip);
        }.bind(this));
    };

    AgentChatApp.prototype.onChipClick = function (e) {
        const chip = e.target.closest('.ac-chip');
        if (!chip) return;
        const p = chip.dataset.prompt || '';
        if (!p) return;
        this.$input.value = p;
        this.autosize();
        this.updateSendState();
        this.send();
    };

    AgentChatApp.prototype.autosize = function () {
        const ta = this.$input;
        ta.style.height = 'auto';
        ta.style.height = Math.min(ta.scrollHeight, 200) + 'px';
    };

    /* 角色按项目过滤：project_id>0 → 全局角色 + 该项目私有；
       project_id=0（个人会话）→ 全部启用角色。
       同步刷新原生 select 与 WelineTreeSelect 角色树。 */
    AgentChatApp.prototype.applyRoleFilter = function (opts) {
        var silent = !!(opts && opts.silent);
        var pid = parseInt(this.projectId, 10) || 0;
        var all = this.allRoles || this.roles || [];
        this.roles = all.filter(function (r) {
            var rpid = parseInt(r.project_id, 10) || 0;
            return pid <= 0 || rpid <= 0 || rpid === pid;
        });
        if (this.$role) {
            var prev = this.$role.value;
            this.fillSelect(this.$role, this.roles, 'name', 'role_id', 'roleId');
            // 原选中角色被过滤掉 → 回退到默认/第一项。
            // BUG-14 修复：个人会话（pid=0）下项目私有角色一律不算「幸存」——
            // 无项目上下文的项目角色会产生身份漂移（主持人自报项目角色身份），
            // 刻意选用可走 followRoleProject 自动切回项目会话。
            var still = Array.prototype.some.call(this.$role.options, function (o) { return o.value === prev; });
            if (still && pid <= 0) {
                var prevRole = all.find(function (r) {
                    return String(r.role_id != null ? r.role_id : r.id) === String(prev);
                });
                if (prevRole && (parseInt(prevRole.project_id, 10) || 0) > 0) still = false;
            }
            if (!still) {
                var def = this.roles.find(function (r) { return parseInt(r.is_default, 10) === 1; }) || this.roles[0];
                if (def) this.$role.value = String(def.role_id != null ? def.role_id : def.id);
            }
            if (this.rolePicker && this.rolePicker.refresh) {
                try { this.rolePicker.refresh({ nodes: this.buildRoleTreeNodes() }); } catch (e) {}
            }
        }
        // silent：openSession/onProjectChange 内部调用——角色同步由调用方负责，
        // 避免 onRoleChange→switchToRoleSession 递归开会话；但 roleId/roleCode 仍同步
        if (silent) {
            var sv = this.$role ? this.$role.value : '';
            var sr = (this.roles || []).find(function (x) {
                return String(x.role_id != null ? x.role_id : x.id) === String(sv);
            });
            this.roleId = sr ? (sr.role_id != null ? sr.role_id : sr.id) : 0;
            this.roleCode = sr ? (sr.code || sr.role_code || '') : '';
        } else {
            this.onRoleChange();
        }
    };

    AgentChatApp.prototype.onProjectChange = function () {
        this.projectId = parseInt(this.$project.value, 10) || 0;
        this.applyRoleFilter({ silent: true });
        // 2026-12-23 用户裁决：切换项目/角色/智能体 → 有对应会话就加载最后一次，没有才新建；
        // 想强制新开走菜单「新会话」（新会话按当前选择生效）。
        this.followSelectionToSession();
        this.renderChips();
        this.loadTasksBadge();
        this.loadDlvBadge();
        this.loadWorkModes();
        this.syncSandboxChip();
        this._mentionTreeData = null; // 项目变了，提及树重拉
        this._mentionTree = null;
        this._mentionExpanded = {};
        this._mentionExpandedInit = false;
        if (this.$tasksPanel && !this.$tasksPanel.hidden) {
            this.loadTasks();
        }
    };

    /* ---------- 团队任务 / 审批面板 ---------- */

    AgentChatApp.prototype.taskStatusLabel = function (s) {
        const map = {
            queued: '排队中', running: '执行中', awaiting_approval: '待审批',
            done: '已完成', failed: '失败', cancelled: '已取消',
        };
        return map[s] || s || '—';
    };

    /* BUG-277：产物面板状态徽标中文化——draft/review 等机器码直出是台账阅读断层
       （后台台账同病灶已修，前端面板同态补齐）。 */
    AgentChatApp.prototype.dlvStatusLabel = function (s) {
        const map = {
            draft: '草稿', review: '待审核', approved: '已批准',
            published: '已发布', archived: '已归档',
        };
        return map[s] || s || '—';
    };

    AgentChatApp.prototype.taskStatusClass = function (s) {
        if (s === 'awaiting_approval') return 'is-awaiting';
        if (s === 'done') return 'is-done';
        if (s === 'failed') return 'is-failed';
        return 'is-' + (s || 'queued');
    };

    /* 任务作用域切换：本会话（发起或执行）/ 本项目。
       面板与角标必须同口径，否则「数得到、看不到」或「看到的不属于我」重演。 */
    AgentChatApp.prototype.renderTasksScope = function () {
        if (!this.$tasksScope) return;
        var sid = parseInt(this.sessionId, 10) || 0;
        var scope = sid > 0 ? this.tasksScope : 'project';
        this.$tasksScope.textContent = scope === 'session' ? '本会话' : '本项目';
        this.$tasksScope.classList.toggle('on', scope === 'session');
        this.$tasksScope.disabled = sid <= 0;
        this.$tasksScope.title = scope === 'session'
            ? '只显示当前会话发起/执行的任务；点击查看本项目全部'
            : '显示本项目全部任务；点击只看当前会话';
        if (this.$tasksBtn) {
            this.$tasksBtn.title = scope === 'session' ? '任务 / 审批（本会话）' : '任务 / 审批（本项目）';
        }
    };

    AgentChatApp.prototype.loadTasksBadge = function () {
        const self = this;
        const sid = parseInt(this.sessionId, 10) || 0;
        const scope = (sid > 0 && this.tasksScope === 'session') ? 'session' : 'project';
        const applyBadge = function (n) {
            if (self.$tasksCount) {
                self.$tasksCount.textContent = String(n);
                self.$tasksCount.hidden = n <= 0;
            }
        };
        if (scope === 'session') {
            Promise.all([
                apiGet(this.taskApiBase + '/tasks?session_id=' + sid + '&status=awaiting_approval').catch(function () { return null; }),
                apiGet(this.taskApiBase + '/tasks?instance_session_id=' + sid + '&status=awaiting_approval').catch(function () { return null; }),
            ]).then(function (results) {
                const ids = {};
                results.forEach(function (res) {
                    if (res && res.success && Array.isArray(res.tasks)) {
                        res.tasks.forEach(function (t) { ids[t.task_id] = 1; });
                    }
                });
                applyBadge(Object.keys(ids).length);
            });
            return;
        }
        const qs = this.projectId > 0 ? ('?project_id=' + this.projectId + '&status=awaiting_approval') : '?status=awaiting_approval';
        apiGet(this.taskApiBase + '/tasks' + qs).then(function (res) {
            const n = res && res.success && Array.isArray(res.tasks) ? res.tasks.length : 0;
            applyBadge(n);
        }).catch(function () {});
    };

    /* BUG-278：巡检/流程产出落 review 态后用户零感知——产物钮加待审核角标，
       与 tasks 面板 awaiting_approval 角标同构（此前产物只能碰巧打开面板才发现）。
       BUG-302：计数专用 count_only 轻量通道——此前拉 326KB 全条目载荷（含内联正文）
       只为取 length，页载+每次状态流转白烧数百 KB。 */
    AgentChatApp.prototype.loadDlvBadge = function () {
        const self = this;
        const sid = parseInt(this.sessionId, 10) || 0;
        // 角标=本会话口径（与面板默认「本会话」一致）；无会话时不显示，避免全局数字挂在空会话上
        if (!sid) {
            if (self.$dlvCount) self.$dlvCount.hidden = true;
            return;
        }
        apiGet(this.dlvApiBase + '/list?status=review&count_only=1&session_id=' + sid).then(function (res) {
            const n = res && res.success && res.data && typeof res.data.count === 'number' ? res.data.count : 0;
            if (self.$dlvCount) {
                self.$dlvCount.textContent = String(n);
                self.$dlvCount.hidden = n <= 0;
            }
        }).catch(function () {});
    };

    /* 面板 top 锚定顶栏底边：顶栏控件多时会换行（实测 95px），写死 top:52px 会盖住按钮 */
    AgentChatApp.prototype.positionTasksPanel = function () {
        if (!this.$tasksPanel || this.$tasksPanel.hidden) return;
        var main = this.root.querySelector('.ac-main');
        var topbar = this.root.querySelector('.ac-topbar');
        if (!main || !topbar) return;
        var top = topbar.getBoundingClientRect().bottom - main.getBoundingClientRect().top + 4;
        this.$tasksPanel.style.top = Math.max(8, top) + 'px';
    };

    AgentChatApp.prototype.closeTasksPanel = function () {
        if (!this.$tasksPanel) return;
        this.$tasksPanel.hidden = true;
        if (this._tasksTimer) { clearInterval(this._tasksTimer); this._tasksTimer = null; }
    };

    AgentChatApp.prototype.toggleTasksPanel = function () {
        if (!this.$tasksPanel) return;
        const show = this.$tasksPanel.hidden;
        this.$tasksPanel.hidden = !show;
        if (show) {
            if (this.closeCollabPanel) this.closeCollabPanel(); // 两面板互斥（与 toggleCollabPanel 对称）
            if (this.closeDlvPanel) this.closeDlvPanel();
            this.positionTasksPanel();
            this.loadTasks();
            const self = this;
            if (this._tasksTimer) clearInterval(this._tasksTimer);
            this._tasksTimer = setInterval(function () { self.loadTasks(); self.loadTasksBadge(); }, 15000);
        } else if (this._tasksTimer) {
            clearInterval(this._tasksTimer);
            this._tasksTimer = null;
        }
    };

    AgentChatApp.prototype.loadTasks = function () {
        const self = this;
        // 待审批任务不因分页被埋没：列表只取最近 50 条，旧的 awaiting_approval 会落在
        // 翻页之外——角标数得到却看不到，也就无法批准/拒绝（用户实测「1 消不掉」）。
        // 作用域（用户 2026-12-24 反馈「任务串了」）：默认只列本会话（发起或执行），
        // 「本项目」才看全项目；每种作用域都双路并行（最近任务 + 待审批任务）。
        const sid = parseInt(this.sessionId, 10) || 0;
        const scope = (sid > 0 && this.tasksScope === 'session') ? 'session' : 'project';
        this.renderTasksScope();
        const scopeParams = scope === 'session'
            ? ['session_id=' + sid, 'instance_session_id=' + sid]
            : [this.projectId > 0 ? ('project_id=' + this.projectId) : ''];
        const urls = [];
        scopeParams.forEach(function (p) {
            const q = p ? ('?' + p) : '';
            urls.push(self.taskApiBase + '/tasks' + q);
            urls.push(self.taskApiBase + '/tasks' + (q ? q + '&' : '?') + 'status=awaiting_approval');
        });
        Promise.all(urls.map(function (u) { return apiGet(u).catch(function () { return null; }); })).then(function (results) {
            if (!self.$tasksList) return;
            const latest = [];
            const awaiting = [];
            results.forEach(function (res, i) {
                if (!(res && res.success && Array.isArray(res.tasks))) return;
                // 偶数腿=最近任务，奇数腿=待审批（与 urls 构造顺序一致）
                (i % 2 === 1 ? awaiting : latest).push.apply(i % 2 === 1 ? awaiting : latest, res.tasks);
            });
            const seen = {};
            const tasks = [];
            awaiting.forEach(function (t) { if (!seen[t.task_id]) { seen[t.task_id] = true; tasks.push(t); } });
            latest.forEach(function (t) { if (!seen[t.task_id]) { seen[t.task_id] = true; tasks.push(t); } });
            if (!tasks.length) {
                self.$tasksList.innerHTML = '';
                self.$tasksList.appendChild(el('div', 'ac-tasks-empty', scope === 'session'
                    ? '本会话暂无任务 · 可切到「本项目」看全部'
                    : '暂无团队任务'));
                return;
            }
            self.$tasksList.innerHTML = '';
            tasks.forEach(function (t) {
                const box = el('div', 'ac-task');
                // BUG-245：任务卡可点击展开详情——列表只下发 200 字符截断 prompt、
                // result_json 完全不下发，不点详情用户永远不知道任务做成了什么
                box.dataset.taskId = t.task_id;
                box.appendChild(el('div', 'ac-task-prompt', '#' + t.task_id + ' ' + (t.prompt || '')));
                const meta = el('div', 'ac-task-meta');
                meta.appendChild(el('span', 'ac-task-caret', '▸'));
                meta.appendChild(el('span', 'ac-task-status ' + self.taskStatusClass(t.status), self.taskStatusLabel(t.status)));
                meta.appendChild(el('span', null, 'by ' + (t.created_by_type || 'system')));
                if (t.status === 'awaiting_approval' && t.created_time) {
                    const days = Math.floor((Date.now() / 1000 - t.created_time) / 86400);
                    if (days >= 1) meta.appendChild(el('span', null, '· 已等待 ' + days + ' 天'));
                }
                if (t.status === 'awaiting_approval' || t.status === 'queued' || t.status === 'failed' || t.status === 'cancelled') {
                    const actions = el('div', 'ac-task-actions');
                    // 语义分列（2026-11-26 PM 验收）：待审批=批准/拒绝；
                    // 排队中不需要批准——reject 端点对 queued 本就执行取消，按钮该叫取消
                    if (t.status === 'awaiting_approval') {
                        const ok = el('button', 'ac-approve', '批准');
                        ok.type = 'button'; ok.dataset.taskId = t.task_id; ok.dataset.action = 'approve';
                        actions.appendChild(ok);
                        const no = el('button', null, '拒绝');
                        no.type = 'button'; no.dataset.taskId = t.task_id; no.dataset.action = 'reject';
                        actions.appendChild(no);
                    } else if (t.status === 'queued') {
                        const cx = el('button', null, '取消');
                        cx.type = 'button'; cx.dataset.taskId = t.task_id; cx.dataset.action = 'reject';
                        actions.appendChild(cx);
                    } else {
                        // 失败/取消可重试（BUG-08）：原 prompt 重新排队执行
                        const rt = el('button', 'ac-approve', '重试');
                        rt.type = 'button'; rt.dataset.taskId = t.task_id; rt.dataset.action = 'retry';
                        rt.title = '以原任务内容重新排队执行';
                        actions.appendChild(rt);
                        // 失败原因内联可见，免去翻监控
                        if (t.error) {
                            const errLine = el('div', 'ac-task-error', String(t.error).slice(0, 160));
                            box.appendChild(errLine);
                        }
                    }
                    meta.appendChild(actions);
                }
                box.appendChild(meta);
                // 详情容器（懒加载：首次点击才拉 /detail，之后缓存）
                const detail = el('div', 'ac-task-detail');
                detail.hidden = true;
                box.appendChild(detail);
                self.$tasksList.appendChild(box);
            });
        }).catch(function () {});
    };

    /* BUG-245：任务卡点击展开/收起详情——全 prompt + 终稿结果 + 错误 + 时间线。
       结果长文本 pre 渲染，不走 markdown（任务结果可能含任意字符） */
    AgentChatApp.prototype.onTaskCardToggle = function (box) {
        const detail = box.querySelector('.ac-task-detail');
        const caret = box.querySelector('.ac-task-caret');
        if (!detail) return;
        const opening = detail.hidden;
        detail.hidden = !opening;
        if (caret) caret.textContent = opening ? '▾' : '▸';
        box.classList.toggle('ac-task-open', opening);
        if (!opening || detail.dataset.loaded) return;
        const taskId = parseInt(box.dataset.taskId, 10) || 0;
        if (taskId <= 0) return;
        detail.innerHTML = '<div class="ac-tasks-empty">加载详情…</div>';
        apiGet(this.taskApiBase + '/detail?task_id=' + taskId).then(function (res) {
            if (!(res && res.success && res.task)) {
                detail.innerHTML = '<div class="ac-tasks-empty">详情加载失败</div>';
                return;
            }
            detail.dataset.loaded = '1';
            const t = res.task;
            detail.innerHTML = '';
            // 全 prompt（列表里的是 200 字符截断版）
            if (t.prompt) {
                const pRow = el('div', 'ac-task-detail-row');
                pRow.appendChild(el('div', 'ac-task-detail-label', '任务内容'));
                pRow.appendChild(el('pre', 'ac-task-detail-pre', String(t.prompt)));
                detail.appendChild(pRow);
            }
            // 终稿结果：result_json 是 JSON 信封，优先解 content 字段
            if (t.result_json) {
                let resultTxt = String(t.result_json);
                try {
                    const parsed = JSON.parse(resultTxt);
                    if (parsed && typeof parsed.content === 'string') resultTxt = parsed.content;
                } catch (e) { /* 非 JSON 原样展示 */ }
                const rRow = el('div', 'ac-task-detail-row');
                rRow.appendChild(el('div', 'ac-task-detail-label', '执行结果'));
                rRow.appendChild(el('pre', 'ac-task-detail-pre', resultTxt));
                detail.appendChild(rRow);
            }
            if (t.error) {
                const eRow = el('div', 'ac-task-detail-row');
                eRow.appendChild(el('div', 'ac-task-detail-label', '错误'));
                eRow.appendChild(el('pre', 'ac-task-detail-pre is-err', String(t.error)));
                detail.appendChild(eRow);
            }
            // 时间线
            const fmt = function (ts) {
                const n = parseInt(ts, 10) || 0;
                if (n <= 0) return '';
                const d = new Date(n * 1000);
                return String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0')
                    + ' ' + String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
            };
            const bits = [];
            if (fmt(t.created_time)) bits.push('创建 ' + fmt(t.created_time));
            if (fmt(t.started_time)) bits.push('开始 ' + fmt(t.started_time));
            if (fmt(t.finished_time)) bits.push('完成 ' + fmt(t.finished_time));
            if (t.assignee_agent_code) bits.push('执行 ' + t.assignee_agent_code);
            if (bits.length) detail.appendChild(el('div', 'ac-task-detail-times', bits.join(' · ')));
        }).catch(function () {
            detail.innerHTML = '<div class="ac-tasks-empty">网络错误</div>';
        });
    };

    AgentChatApp.prototype.onTaskAction = function (e) {
        const btn = e.target.closest('button[data-action]');
        if (!btn) {
            // 非操作按钮的卡片点击 → 展开/收起详情（BUG-245）
            const box = e.target.closest('.ac-task');
            if (box) this.onTaskCardToggle(box);
            return;
        }
        e.stopPropagation();
        const taskId = parseInt(btn.dataset.taskId, 10) || 0;
        const action = btn.dataset.action;
        if (taskId <= 0) return;
        btn.disabled = true;
        const path = action === 'approve' ? '/approve' : (action === 'retry' ? '/retry' : '/reject');
        const self = this;
        apiPost(this.taskApiBase + path, { task_id: taskId }).then(function (res) {
            if (res && res.success) {
                if (action === 'retry' && window.agentToast) {
                    window.agentToast.success('已重新排队，任务 #' + (res.task_id || ''));
                }
                self.loadTasks();
                self.loadTasksBadge();
            } else {
                btn.disabled = false;
                notify((res && res.msg) || '操作失败');
            }
        }).catch(function () {
            btn.disabled = false;
            notify('网络错误');
        });
    };

    /* ---------- 会话消息增量轮询：@派单 queue 回流/实例应答实时进会话 ---------- */

    AgentChatApp.prototype.startMessagePoll = function () {
        var self = this;
        this.stopMessagePoll();
        if (!this.sessionId) return;
        this._pollTimer = setInterval(function () {
            if (document.hidden || !self.sessionId) return;
            self.pollNewMessages();
        }, 8000);
    };

    AgentChatApp.prototype.stopMessagePoll = function () {
        if (this._pollTimer) { clearInterval(this._pollTimer); this._pollTimer = null; }
    };

    AgentChatApp.prototype.pollNewMessages = function () {
        var self = this;
        // 回合进行中不轮询追加：本回合 user/assistant 消息已由流式实时渲染，
        // 服务端落库后 poll 会把同一对消息再画一遍（重复气泡）
        if (!this.sessionId || !this._lastMsgId || this.sending) return;
        apiGet(this.apiBase + '/history?session_id=' + this.sessionId + '&after_id=' + this._lastMsgId + '&limit=50')
            .then(function (res) {
                if (!res || !res.success) return;
                const msgs = (res.data && res.data.messages) || [];
                if (!msgs.length) return;
                let appended = 0;
                msgs.forEach(function (m) {
                    const mid = parseInt(m.message_id || 0, 10) || 0;
                    if (mid > 0 && self._pollAppendIds && self._pollAppendIds[mid]) return;
                    if (mid > 0) {
                        self._pollAppendIds = self._pollAppendIds || {};
                        self._pollAppendIds[mid] = true;
                        if (mid > self._lastMsgId) self._lastMsgId = mid;
                    }
                    const mr = String(m.role || '');
                    // 转述触发指令（dispatch-relay-identity）：内部唤醒消息，不进气泡流
                    if (mr === 'user' && m.meta_json) {
                        let rlMeta = null;
                        try { rlMeta = typeof m.meta_json === 'string' ? JSON.parse(m.meta_json) : m.meta_json; } catch (eRl) { rlMeta = null; }
                        if (rlMeta && rlMeta.kind === 'dispatch_relay') return;
                    }
                    // 工具行历史重建（与 openSession 同口径）：不渲染裸 JSON
                    // BUG-342a（2026-12-03）同口径：步卡延后到正文气泡落位后渲染——
                    // 恢复「先说后调」生成序，不再倒置成「先调后说」
                    let deferredTcs = null;
                    if (mr === 'assistant' && m.tool_calls) {
                        let tcs = null;
                        try { tcs = typeof m.tool_calls === 'string' ? JSON.parse(m.tool_calls) : m.tool_calls; } catch (eTc2) { tcs = null; }
                        if (Array.isArray(tcs) && tcs.length) {
                            deferredTcs = tcs;
                        }
                    }
                    if (mr === 'tool') {
                        const resText2 = String(m.content || '');
                        let resOk2 = true;
                        try {
                            const ro2 = JSON.parse(resText2);
                            if (ro2 && (ro2.error || ro2.success === false)) resOk2 = false;
                        } catch (eRo2) {}
                        self.resolveToolStep({
                            tool_call_id: m.tool_call_id || '',
                            skill_code: m.tool_name || 'tool',
                            success: resOk2,
                            result: resOk2 ? resText2 : undefined,
                            error: resOk2 ? undefined : resText2
                        });
                        appended++;
                        return;
                    }
                    if (self.activeTools && mr !== 'assistant') self.finalizeToolsBlock();
                    // BUG-61：真空 assistant 行跳过渲染（与 openSession 同口径）——
                    // 中断/失败遗迹空白泡无信息量；失败/中断以 ⚠ 说明行呈现。
                    // BUG-342a 同族：纯工具载体行跳正文气泡但延后工具步仍须落位
                    if (mr === 'assistant' && !String(m.content || '').trim()) {
                        if (deferredTcs) {
                            deferredTcs.forEach(function (tc) {
                                if (!tc || !tc.function) return;
                                self.appendToolStep({
                                    tool_call_id: tc.id || '',
                                    skill_code: tc.function.name || 'tool',
                                    arguments: tc.function.arguments || ''
                                });
                            });
                            appended++;
                        }
                        return;
                    }
                    const role = mr === 'user' ? 'user' : (mr === 'system' ? 'system' : 'assistant');
                    const metaParts = [];
                    var agentDisp = self.agentDisplayOf(m.agent_code || '');
                    // 模型码 likewise：grok/grok-4.7 供应商前缀路径对用户无意义，取尾段
                    var modelDisp = m.model_code || '';
                    if (modelDisp && modelDisp.indexOf('/') !== -1) {
                        modelDisp = modelDisp.split('/').pop();
                    }
                    const who = agentDisp || modelDisp ? [agentDisp, modelDisp].filter(Boolean).join(' / ') : '';
                    if (who) metaParts.push(who);
                    // 选择问题卡：异步投递（牵头人 report 投递等）经轮询出现——渲染为交互卡
                    if (mr === 'system' && m.meta_json) {
                        let cqMeta = null;
                        try { cqMeta = typeof m.meta_json === 'string' ? JSON.parse(m.meta_json) : m.meta_json; } catch (eCq) { cqMeta = null; }
                        if (cqMeta && cqMeta.kind === 'choice_question') {
                            self.appendChoiceCard(cqMeta, { messageId: mid });
                            appended++;
                            return;
                        }
                        // 巡检汇报卡：轮询新到=用户未见，渲染卡片并触发桌面通知唤回
                        if (cqMeta && cqMeta.kind === 'team_report') {
                            cqMeta._messageId = mid;
                            self.appendTeamReportCard(cqMeta, { messageId: mid, content: m.content || '' });
                            self.reportAttentionPing(cqMeta, m.content || '');
                            appended++;
                            return;
                        }
                    }
                    if (role === 'system') {
                        metaParts.unshift(String(m.content || '').indexOf('【团队派单结果】') === 0 ? '协作回流' : '系统');
                    } else if (mr === 'assistant') {
                        // mention_context_reply：被 @ 角色的应答，标注身份；
                        // finish=max_steps：工具轮数上限标记 → 「继续」入口
                        let msgMeta = null;
                        try {
                            msgMeta = typeof m.meta_json === 'string' ? JSON.parse(m.meta_json) : (m.meta_json || {});
                        } catch (e) { msgMeta = null; }
                        if (msgMeta && msgMeta.kind === 'mention_context_reply') {
                            const rid = parseInt(m.role_id || (msgMeta && msgMeta.role_id) || 0, 10) || 0;
                            metaParts.unshift(rid > 0 ? ('💬 ' + self.roleNameOf(rid)) : '💬 协作应答');
                        }
                        if (msgMeta && msgMeta.finish === 'max_steps') {
                            self.appendMessage(role, m.content || '', { meta: metaParts.join(' · '), messageId: mid, finishMaxSteps: true });
                            appended++;
                            return;
                        }
                    }
                    self.appendMessage(role, m.content || '', { meta: metaParts.join(' · '), messageId: mid });
                    appended++;
                    // BUG-342a：正文气泡落位后再渲染本 iteration 的工具步（与 openSession 同口径）
                    if (deferredTcs) {
                        deferredTcs.forEach(function (tc) {
                            if (!tc || !tc.function) return;
                            self.appendToolStep({
                                tool_call_id: tc.id || '',
                                skill_code: tc.function.name || 'tool',
                                arguments: tc.function.arguments || ''
                            });
                        });
                    }
                });
                if (appended > 0) self.scrollBottom();
            }).catch(function () {});
    };

    /* ---------- 协作动态面板：mention 审计时间线（谁 @ 谁、怎么投、结果如何） ---------- */

    AgentChatApp.prototype.positionCollabPanel = function () {
        if (!this.$collabPanel || this.$collabPanel.hidden) return;
        var main = this.root.querySelector('.ac-main');
        var topbar = this.root.querySelector('.ac-topbar');
        if (!main || !topbar) return;
        var top = topbar.getBoundingClientRect().bottom - main.getBoundingClientRect().top + 4;
        this.$collabPanel.style.top = Math.max(8, top) + 'px';
    };

    AgentChatApp.prototype.closeCollabPanel = function () {
        if (!this.$collabPanel) return;
        this.$collabPanel.hidden = true;
        if (this._collabTimer) { clearInterval(this._collabTimer); this._collabTimer = null; }
    };

    AgentChatApp.prototype.toggleCollabPanel = function () {
        if (!this.$collabPanel) return;
        var show = this.$collabPanel.hidden;
        this.$collabPanel.hidden = !show;
        if (this.closeTasksPanel) this.closeTasksPanel();
        if (this.closeDlvPanel) this.closeDlvPanel();
        if (show) {
            this.positionCollabPanel();
            this.loadCollab();
            var self = this;
            if (this._collabTimer) clearInterval(this._collabTimer);
            this._collabTimer = setInterval(function () { self.loadCollab(); }, 15000);
        } else if (this._collabTimer) {
            clearInterval(this._collabTimer);
            this._collabTimer = null;
        }
    };

    AgentChatApp.prototype.actorNameOf = function (m) {
        var bt = String(m.created_by_type || '');
        if (bt === 'user') return '我';
        var rid = parseInt(m.actor_role_id, 10) || 0;
        if (rid > 0) return this.roleNameOf(rid);
        var code = String(m.actor_agent_code || '');
        if (code) {
            var a = (this.agents || []).find(function (x) { return x.code === code; });
            if (a) return a.name || code;
            var r = (this.allRoles || this.roles || []).find(function (x) { return x.code === code || x.role_code === code; });
            if (r) return r.name || code;
            return code;
        }
        return bt || 'system';
    };

    AgentChatApp.prototype.collabStatusMeta = function (status) {
        var map = {
            done: ['已完成', 'is-done'], guided: ['已引导', 'is-done'],
            queued: ['排队中', 'is-queued'], recorded: ['已记录', ''],
            failed: ['失败', 'is-failed'], needs_context: ['缺上下文', 'is-awaiting'],
            cancelled: ['已取消', 'is-failed'],
        };
        return map[status] || [status || '—', ''];
    };

    AgentChatApp.prototype.loadCollab = function () {
        var self = this;
        if (!this.$collabList) return;
        var qs = '?limit=60';
        var pid = parseInt(this.projectId, 10) || 0;
        if (pid > 0) qs += '&project_id=' + pid;
        apiGet(this.apiBase + '/mentions' + qs).then(function (res) {
            if (!res || !res.success) return;
            const items = (res.data && res.data.mentions) || [];
            self.$collabList.innerHTML = '';
            if (!items.length) {
                self.$collabList.innerHTML = '<div class="ac-tasks-empty">暂无协作记录——在会话里 @ 角色/智能体即可看到配合过程</div>';
                return;
            }
            items.forEach(function (m) {
                const box = el('div', 'ac-collab-item');
                box.dataset.mentionId = m.mention_id;
                const head = el('div', 'ac-collab-head');
                const ts = parseInt(m.created_time, 10) || 0;
                let timeTxt = '';
                if (ts > 0) {
                    const d = new Date(ts * 1000);
                    timeTxt = String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0') + ' ' + String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
                }
                head.appendChild(el('span', 'ac-collab-time', timeTxt));
                head.appendChild(el('span', 'ac-collab-flow',
                    self.actorNameOf(m) + ' ＠ ' + (m.target_label || m.target_agent_code || ('#' + (m.target_role_id || '?')))));
                const st = self.collabStatusMeta(m.status);
                head.appendChild(el('span', 'ac-task-status ' + st[1], st[0]));
                box.appendChild(head);
                const meta = el('div', 'ac-collab-meta');
                const delivery = String(m.delivery_mode || '');
                // 线协议词翻译（2026-11-26 PM 验收）：queue/sync/interrupt/guide 是机器语义，
                // 用户面该看人话——与派单弹层四选项文案对齐
                const deliveryLabels = { queue: '排队', sync: '即时', interrupt: '打断', guide: '引导' };
                if (delivery) meta.appendChild(el('span', 'ac-collab-tag', deliveryLabels[delivery] || delivery));
                if (parseInt(m.mention_depth, 10) > 0) meta.appendChild(el('span', 'ac-collab-tag', '深度' + m.mention_depth));
                if (parseInt(m.task_id, 10) > 0) meta.appendChild(el('span', 'ac-collab-tag', '任务#' + m.task_id));
                if (m.error) meta.appendChild(el('span', 'ac-collab-err', String(m.error).slice(0, 120)));
                if (meta.childNodes.length) box.appendChild(meta);
                const excerpt = String(m.prompt_excerpt || '');
                if (excerpt) {
                    // BUG-246：折叠态给一行预览——「说了什么」是协作卡的核心信息，
                    // 全隐藏+cursor:default 用户根本不知道能点开
                    const firstLine = String(excerpt.split('\n')[0] || excerpt);
                    box.appendChild(el('div', 'ac-collab-preview', firstLine));
                    const ex = el('div', 'ac-collab-excerpt', excerpt);
                    ex.hidden = true;
                    box.appendChild(ex);
                    box.classList.add('has-excerpt');
                    head.appendChild(el('span', 'ac-collab-caret', '▸'));
                }
                self.$collabList.appendChild(box);
            });
        }).catch(function () {});
    };

    AgentChatApp.prototype.onCollabItemClick = function (e) {
        var item = e.target.closest('.ac-collab-item');
        if (!item || !item.classList.contains('has-excerpt')) return;
        var ex = item.querySelector('.ac-collab-excerpt');
        var pv = item.querySelector('.ac-collab-preview');
        var caret = item.querySelector('.ac-collab-caret');
        if (!ex) return;
        var opening = ex.hidden;
        ex.hidden = !opening;
        // 展开时隐去一行预览（全文里第一行就是它），收起时还原
        if (pv) pv.hidden = opening;
        if (caret) caret.textContent = opening ? '▾' : '▸';
    };

    /* ---------- 产物管理面板：本会话/全部产出召回 + 搜索 + 行内格式预览 ---------- */

    AgentChatApp.prototype.positionDlvPanel = function () {
        if (!this.$dlvPanel || this.$dlvPanel.hidden) return;
        var main = this.root.querySelector('.ac-main');
        var topbar = this.root.querySelector('.ac-topbar');
        if (!main || !topbar) return;
        var top = topbar.getBoundingClientRect().bottom - main.getBoundingClientRect().top + 4;
        this.$dlvPanel.style.top = Math.max(8, top) + 'px';
    };

    AgentChatApp.prototype.closeDlvPanel = function () {
        if (!this.$dlvPanel) return;
        this.$dlvPanel.hidden = true;
        if (this._dlvTimer) { clearTimeout(this._dlvTimer); this._dlvTimer = null; }
    };

    AgentChatApp.prototype.syncDlvScopeBtn = function () {
        if (!this.$dlvScope) return;
        var sid = parseInt(this.sessionId, 10) || 0;
        var scopeAll = this._dlvScopeAll || sid <= 0; // 无会话时只能全部
        this.$dlvScope.textContent = scopeAll ? '全部产物' : '本会话';
        this.$dlvScope.classList.toggle('on', !scopeAll);
        this.$dlvScope.title = scopeAll
            ? '当前显示全部产物——点击切回本会话'
            : '当前显示本会话产物——点击看全部';
    };

    AgentChatApp.prototype.toggleDlvPanel = function () {
        if (!this.$dlvPanel) return;
        var show = this.$dlvPanel.hidden;
        this.$dlvPanel.hidden = !show;
        if (this.closeTasksPanel) this.closeTasksPanel();
        if (this.closeCollabPanel) this.closeCollabPanel();
        if (show) {
            this.syncDlvScopeBtn();
            this.positionDlvPanel();
            this.loadDlv();
        }
    };

    AgentChatApp.prototype.loadDlv = function () {
        var self = this;
        if (!this.$dlvList) return;
        // BUG-326（2026-12-03 R200）：游标翻页状态——切会话/搜索/刷新时重置。
        // 原实现固定 limit=100 无翻页，存量超 100 件后更早产物静默截肢零入口。
        this._dlvBeforeId = 0;
        this._dlvHasMore = false;
        this.$dlvList.innerHTML = '<div class="ac-tasks-empty">加载中…</div>';
        this._loadDlvPage(true);
    };

    AgentChatApp.prototype._loadDlvPage = function (firstPage) {
        var self = this;
        var sid = parseInt(this.sessionId, 10) || 0;
        var scopeAll = this._dlvScopeAll || sid <= 0;
        var qs = '?limit=100';
        if (!scopeAll) qs += '&session_id=' + sid;
        if (this._dlvBeforeId > 0) qs += '&before_id=' + this._dlvBeforeId;
        var q = this.$dlvQ ? this.$dlvQ.value.trim() : '';
        if (q) qs += '&q=' + encodeURIComponent(q);
        apiGet(this.dlvApiBase + '/list' + qs).then(function (res) {
            if (firstPage) self.$dlvList.innerHTML = '';
            var moreBtn = self.$dlvList.querySelector('.ac-dlv-more');
            if (moreBtn) moreBtn.remove();
            var list = res && res.success && res.data && Array.isArray(res.data.list) ? res.data.list : [];
            if (!list.length && firstPage) {
                self.$dlvList.innerHTML = '<div class="ac-tasks-empty">'
                    + (scopeAll
                        ? '暂无产物——会话/流程产出会自动登记到这里'
                        : '本会话暂无产物<br><small>点上方「本会话」按钮可切换查看全部产物</small>') + '</div>';
                return;
            }
            list.forEach(function (d) { self.$dlvList.appendChild(self.dlvItemEl(d)); });
            if (list.length) {
                self._dlvBeforeId = parseInt(list[list.length - 1].deliverable_id, 10) || 0;
            }
            self._dlvHasMore = !!(res && res.success && res.data && res.data.has_more);
            if (self._dlvHasMore && self._dlvBeforeId > 0) {
                var btn = el('button', 'ac-dlv-more ac-tasks-btn', '↓ 加载更早产物');
                btn.type = 'button';
                btn.style.display = 'block';
                btn.style.width = '100%';
                btn.style.margin = '8px 0';
                btn.addEventListener('click', function () {
                    btn.disabled = true;
                    btn.textContent = '加载中…';
                    self._loadDlvPage(false);
                });
                self.$dlvList.appendChild(btn);
            }
        }).catch(function () {
            if (firstPage) self.$dlvList.innerHTML = '<div class="ac-tasks-empty">加载失败</div>';
        });
    };

    AgentChatApp.prototype.dlvItemEl = function (d) {
        var item = el('div', 'ac-dlv-item');
        item.dataset.dlvId = d.deliverable_id;
        var top = el('div', 'ac-dlv-top');
        top.appendChild(el('span', 'ac-dlv-name', d.name || ('#' + d.deliverable_id)));
        if (d.status) top.appendChild(el('span', 'ac-task-status', this.dlvStatusLabel(d.status)));
        if (window.AgentDeliverableUI && window.AgentDeliverableUI.tagWrap) {
            var selfTag = this;
            var tagWrap = window.AgentDeliverableUI.tagWrap(d, {
                onPlatformTag: function (tag, platform) { selfTag.republishDlvToPlatform(d, platform); },
            });
            if (tagWrap) top.appendChild(tagWrap);
        }
        top.appendChild(el('span', 'ac-dlv-caret', '▸'));
        item.appendChild(top);
        // 发布进行中/已发布：状态徽标直接反映发布状态机（详情加载与轮询持续同步）
        this.applyPublishBadge(top.querySelector('.ac-task-status'), d.publish_state);
        var meta = [];
        if (d.type) meta.push(String(d.type));
        if (d.session_title) meta.push('💬 ' + d.session_title);
        else if (parseInt(d.session_id, 10) > 0) meta.push('💬 会话#' + d.session_id);
        if (d.path) meta.push(String(d.path));
        else if (d.url) meta.push(String(d.url).slice(0, 60));
        item.appendChild(el('div', 'ac-dlv-meta', meta.join(' · ')));
        // 服务端派生发布摘要（平台达成/门禁），不依赖智能体写的标签
        var pubSum = d.publish_summary;
        if (pubSum && (pubSum.label || parseInt(pubSum.total, 10) > 0)) {
            var bits = [];
            if (pubSum.label) bits.push(pubSum.label);
            if (parseInt(pubSum.total, 10) > 0) {
                bits.push('平台 ' + (pubSum.reached || 0) + '/' + pubSum.total + (pubSum.gate_pass ? ' ✓' : ' · 门禁未过'));
            } else if (pubSum.missing && pubSum.missing.length) {
                bits.push('缺 ' + pubSum.missing.slice(0, 3).join('/'));
            }
            item.appendChild(el('div', 'ac-dlv-meta ac-dlv-pubsum', bits.join(' · ')));
        }
        var exp = el('div', 'ac-dlv-expand');
        exp.hidden = true;
        item.appendChild(exp);
        item._dlvData = d;
        item._dlvExp = exp;
        return item;
    };

    /* R272：平台标签点击 → 定向加发（派单收敛该平台，标签终态由角色回写覆盖） */
    AgentChatApp.prototype.republishDlvToPlatform = function (d, platform) {
        var self = this;
        var did = parseInt(d.deliverable_id, 10) || 0;
        if (!did) return;
        apiPost(this.dlvApiBase + '/publish', {
            deliverable_id: did,
            platform: platform,
            instruction: '把产物发布到「' + platform + '」平台',
        }).then(function (res) {
            if (res && res.success) {
                if (typeof notify === 'function') notify('已派单定向发布到「' + platform + '」（完成后该平台标签会更新）', 'success');
                // 就地补「平台·发布中」标签（后端已落库，列表刷新前即时反馈）
                var item = self.$dlvList ? self.$dlvList.querySelector('.ac-dlv-item[data-dlv-id="' + did + '"]') : null;
                var top = item ? item.querySelector('.ac-dlv-top') : null;
                if (top && window.AgentDeliverableUI) {
                    var tw = window.AgentDeliverableUI.tagWrap({
                        tags: [{ label: platform + '·发布中', severity: 'low' }],
                    }, {
                        onPlatformTag: function (t, p) { self.republishDlvToPlatform(d, p); },
                    });
                    if (tw) top.insertBefore(tw, top.querySelector('.ac-dlv-caret'));
                }
            } else if (typeof notify === 'function') {
                notify((res && res.msg) || '平台定向发布派单失败');
            }
        }).catch(function () {
            if (typeof notify === 'function') notify('平台定向发布派单失败：网络错误');
        });
    };

    /* 发布状态机 → 顶部状态徽标：dispatched/running=发布中、published=已发布、
       failed=发布失败；idle 回退原始状态文案。原状态存 dataset.origLabel 不丢。 */
    AgentChatApp.prototype.applyPublishBadge = function (badge, publishState) {
        if (!badge) return;
        var st = String(publishState || 'idle');
        if (!badge.dataset.origLabel) badge.dataset.origLabel = badge.textContent;
        if (st === 'dispatched' || st === 'running') {
            badge.textContent = '发布中';
            badge.dataset.publishState = st;
        } else if (st === 'published') {
            badge.textContent = '已发布';
            badge.dataset.publishState = 'published';
        } else if (st === 'failed') {
            badge.textContent = '发布失败';
            badge.dataset.publishState = 'failed';
        } else {
            badge.textContent = badge.dataset.origLabel;
            delete badge.dataset.publishState;
        }
    };

    /* R271 发布状态机条：初始渲染与轮询共用。dispatched 也显示「发布中」——
       用户点「派单发布」后的心智就是发布已开始，排队只是细节。 */
    AgentChatApp.prototype.renderPublishStateBar = function (exp, full) {
        if (!exp) return;
        var pubState = String(full.publish_state || 'idle');
        var itemEl = exp.closest ? exp.closest('.ac-dlv-item') : null;
        this.applyPublishBadge(itemEl ? itemEl.querySelector('.ac-dlv-top .ac-task-status') : null, pubState);
        var old = exp.querySelector('.ac-dlv-pstate');
        if (pubState === 'idle') {
            if (old) old.remove();
            return;
        }
        var PS_TXT = {
            dispatched: '⚙️ 发布中（已派单，排队执行）',
            running: '⚙️ 发布中，发布者正在执行',
            published: '✅ 发布成功',
            failed: '❌ 发布失败',
        };
        var psBar = old || el('div', 'ac-dlv-pstate');
        psBar.textContent = PS_TXT[pubState] || pubState;
        psBar.dataset.state = pubState;
        if (full.publish_note) {
            var noteText = String(full.publish_note).slice(0, 160);
            psBar.title = String(full.publish_note);
            psBar.appendChild(el('span', 'ac-dlv-pstate-note', ' — ' + noteText));
        }
        if (parseInt(full.publish_task_id || 0, 10) > 0) {
            psBar.appendChild(el('span', 'ac-dlv-pstate-task', ' 任务#' + full.publish_task_id));
        }
        // R275 核验结论：任务 done ≠ 真上线——服务端 URL 探测四态独立展示
        var VFY_TXT = {
            confirmed: ' ✔已核验真可访问',
            blocked: ' ◌平台拦爬虫未定论',
            failed: ' ✘核验失败不可访问',
            unverified: ' ？无回执证据待核实',
        };
        var vfyState = String(full.publish_verify || 'none');
        if (pubState === 'published' && VFY_TXT[vfyState]) {
            var vSpan = el('span', 'ac-dlv-pstate-verify vfy-' + vfyState, VFY_TXT[vfyState]);
            if (full.publish_verify_note) vSpan.title = String(full.publish_verify_note);
            psBar.appendChild(vSpan);
        }
        if (!old) exp.appendChild(psBar);
    };

    /* 发布状态轮询：面板内 dispatched/running 条目每 12s 拉 detail 就地更新，
       全部终态即停。派单后「发布中→成功/失败」不再要求用户手动重开面板。 */
    /* 平台发布矩阵：逐平台一行（状态 + 公开链接 / 原因 / 用户需做的一步）。
       数据来自 detail.platforms（服务端权威记录），没有记录时整块移除。 */
    AgentChatApp.prototype.renderPlatformMatrix = function (exp, platforms) {
        if (!exp) return;
        var old = exp.querySelector('.ac-dlv-plat');
        if (!Array.isArray(platforms) || !platforms.length) {
            if (old) old.remove();
            return;
        }
        var STATE_TXT = {
            published: '✅ 已公开', submitted: '🕓 审核中', publishing: '⏳ 发布中',
            failed: '❌ 未发布', blocked: '⛔ 待用户操作', skipped: '⏸ 未开通', pending: '· 未开始',
        };
        var box = old || el('div', 'ac-dlv-plat');
        box.innerHTML = '';
        platforms.forEach(function (pl) {
            var row = el('div', 'ac-dlv-plat-row');
            row.appendChild(el('span', 'ac-dlv-plat-name', String(pl.platform || '')));
            row.appendChild(el('span', 'ac-dlv-plat-state', STATE_TXT[pl.state] || String(pl.state || '')));
            if (pl.url) {
                var a = el('a', 'ac-dlv-plat-url', String(pl.url));
                a.href = String(pl.url);
                a.target = '_blank';
                a.rel = 'noopener';
                row.appendChild(a);
            }
            var note = String(pl.reason || '');
            if (pl.user_step) note += (note ? ' · ' : '') + '需要你：' + String(pl.user_step);
            if (note) {
                var n = el('span', 'ac-dlv-plat-note', note);
                n.title = note;
                row.appendChild(n);
            }
            box.appendChild(row);
        });
        if (!old) exp.appendChild(box);
    };

    AgentChatApp.prototype.startPublishStatePoll = function () {
        var self = this;
        if (this._pubPollTimer) return;
        var tick = function () {
            self._pubPollTimer = null;
            var items = self.$dlvList ? Array.prototype.slice.call(self.$dlvList.querySelectorAll('.ac-dlv-item')).filter(function (it) {
                var d = it._dlvData || {};
                return ['dispatched', 'running'].indexOf(String(d.publish_state || '')) >= 0;
            }).slice(0, 5) : [];
            if (!items.length) return;
            items.forEach(function (it) {
                var id = parseInt(it.dataset.dlvId, 10) || 0;
                if (!id) return;
                apiGet(self.dlvApiBase + '/detail?id=' + id).then(function (res) {
                    var full = res && res.success && res.data ? res.data : null;
                    if (!full) return;
                    it._dlvData = Object.assign(it._dlvData || {}, full);
                    self.renderPublishStateBar(it._dlvExp, full);
                }).catch(function () {});
            });
            self._pubPollTimer = setTimeout(tick, 12000);
        };
        this._pubPollTimer = setTimeout(tick, 12000);
    };

    AgentChatApp.prototype.onDlvItemClick = function (e) {
        var item = e.target.closest('.ac-dlv-item');
        if (!item) return;
        var exp = item._dlvExp;
        var d = item._dlvData || {};
        if (!exp) return;
        if (!exp.hidden) {
            exp.hidden = true;
            item.classList.remove('ac-dlv-item-open');
            return;
        }
        exp.hidden = false;
        item.classList.add('ac-dlv-item-open');
        var self = this;
        exp.innerHTML = '<div class="ac-tasks-empty">加载预览…</div>';
        var did = parseInt(d.deliverable_id, 10) || 0;
        apiGet(this.dlvApiBase + '/detail?id=' + did).then(function (res) {
            var full = (res && res.success && res.data) ? res.data : d;
            exp.innerHTML = '';
            var bar = el('div', 'ac-dlv-pbar');
            if (window.AgentDeliverableUI) {
                var chip = window.AgentDeliverableUI.sessionChip(full);
                if (chip) bar.appendChild(chip);
                // 会话 chip 指向来源会话——本面板场景下跳转前先关面板
                chip && chip.addEventListener('click', function () { self.closeDlvPanel(); });
            }
            var dl = el('a', 'ac-dlv-dl', '⬇ 下载');
            dl.href = self.dlvApiBase + '/download?id=' + encodeURIComponent(did);
            dl.setAttribute('download', '');
            dl.addEventListener('click', function (ev) { ev.stopPropagation(); });
            bar.appendChild(dl);
            // BUG-277：审批闭环——review 态产物给用户批准/退回入口（此前仅智能体侧
            // OrgRouteSkill 可流转，用户侧零触达，review 态永卡死）。
            // BUG-337：状态机覆盖补全——draft 态无送审、approved 态无发布，
            // 前端用户主战场两断头（后端 API 白名单全通、后台 listing 双钮齐备）。
            // 实证 DB draft 286 件（7 天新增 196）vs review 51——用户根本无从送审，
            // 审批闭环在 draft 态断头是积压主因。
            var curStatus = String(full.status || d.status || '');
            var mkStatusBtn = function (label, toStatus, tone) {
                var b = el('button', 'ac-dlv-status-btn', label);
                b.type = 'button';
                if (tone) b.dataset.tone = tone;
                b.addEventListener('click', function (ev) {
                    ev.stopPropagation();
                    b.disabled = true;
                    apiPost(self.dlvApiBase + '/status', { deliverable_id: did, status: toStatus }).then(function (res2) {
                        if (res2 && res2.success) {
                            d.status = toStatus;
                            var badge = item.querySelector('.ac-dlv-top .ac-task-status');
                            if (badge) badge.textContent = self.dlvStatusLabel(toStatus);
                            /* BUG-302：列表无状态过滤（批准/退回后条目从不消失），
                               状态徽标已就地翻转——loadDlv() 全表重载（326KB）纯浪费，
                               一次审批此前烧 652KB 双重载。审批按钮随状态流转
                               失去意义一并摘除（防止对 approved 产物重复批准）。 */
                            Array.prototype.forEach.call(bar.querySelectorAll('.ac-dlv-status-btn'), function (sb) { sb.remove(); });
                            self.loadDlvBadge();
                        } else {
                            b.disabled = false;
                            if (typeof notify === 'function') notify((res2 && res2.msg) || '状态更新失败');
                        }
                    }).catch(function () {
                        b.disabled = false;
                        if (typeof notify === 'function') notify('状态更新失败：网络错误');
                    });
                });
                return b;
            };
            // R269：发布上线 = @ 派单给产物来源智能体去真实发布（不是本地翻状态）。
            // 派单后任务入队，角色拿到发布回执后自会把产物置 published——本地只提示。
            var mkPublishBtn = function (label) {
                var b = el('button', 'ac-dlv-status-btn', label);
                b.type = 'button';
                b.dataset.tone = 'success';
                b.title = '派单给产物来源智能体，把产物真实发布到线上';
                b.addEventListener('click', function (ev) {
                    ev.stopPropagation();
                    b.disabled = true;
                    var orig = b.textContent;
                    b.textContent = '派单中…';
                    apiPost(self.dlvApiBase + '/publish', { deliverable_id: did }).then(function (res2) {
                        if (res2 && res2.success) {
                            if (typeof notify === 'function') notify((res2.msg || '已派单发布') + '（完成后产物状态会更新为已发布）', 'success');
                            // 「发布中」标签就地补上（后端已落标签），状态仍待角色回写
                            var top = item.querySelector('.ac-dlv-top');
                            if (top && window.AgentDeliverableUI && window.AgentDeliverableUI.tagWrap) {
                                var existing = top.querySelector('.dlv-tags');
                                if (!existing) {
                                    var tw = window.AgentDeliverableUI.tagWrap({ tags: [{ label: '发布中', severity: 'info' }] });
                                    if (tw) top.insertBefore(tw, top.querySelector('.ac-dlv-caret'));
                                }
                            }
                            // 状态条立即翻「发布中」并开始轮询：点击后立刻有反馈，
                            // 后续 dispatched→running→published/failed 自动就地更新
                            var dd = item._dlvData || d;
                            dd.publish_state = 'dispatched';
                            if (res2.data && res2.data.task_id) dd.publish_task_id = res2.data.task_id;
                            dd.publish_note = res2.msg || '已派单，等待发布者执行';
                            item._dlvData = dd;
                            self.renderPublishStateBar(item._dlvExp, dd);
                            self.startPublishStatePoll();
                            b.textContent = '发布中…';
                        } else {
                            b.disabled = false;
                            b.textContent = orig;
                            if (typeof notify === 'function') notify((res2 && res2.msg) || '发布派单失败');
                        }
                    }).catch(function () {
                        b.disabled = false;
                        b.textContent = orig;
                        if (typeof notify === 'function') notify('发布派单失败：网络错误');
                    });
                });
                return b;
            };
            if (curStatus === 'review') {
                bar.appendChild(mkStatusBtn('✓ 批准', 'approved', 'success'));
                bar.appendChild(mkStatusBtn('↩ 退回', 'draft', ''));
            } else if (curStatus === 'draft') {
                bar.appendChild(mkStatusBtn('⬆ 送审', 'review', ''));
                bar.appendChild(mkPublishBtn('🚀 直接发布上线'));
            } else if (curStatus === 'approved') {
                bar.appendChild(mkPublishBtn('🚀 发布上线'));
            } else if (curStatus && curStatus !== 'published' && curStatus !== 'archived') {
                // 其它未发布态也允许直接派发上线
                bar.appendChild(mkPublishBtn('🚀 发布上线'));
            }
            exp.appendChild(bar);
            // R271：发布状态机条（dispatched/running/published/failed + 备注）——
            // 用户@后随时可见「在不在发、成没成功」，不靠猜。抽成方法供轮询就地更新。
            self.renderPublishStateBar(exp, full);
            // 平台矩阵：逐平台状态/链接/原因（服务端权威记录，detail.platforms）
            self.renderPlatformMatrix(exp, full.platforms);
            self.startPublishStatePoll();
            if (window.AgentDeliverableUI) {
                exp.appendChild(window.AgentDeliverableUI.previewEl(full, {}));
            } else if (full.content) {
                var pre = el('pre', 'ac-dlv-content', full.content.slice(0, 8000));
                exp.appendChild(pre);
            }
        }).catch(function () {
            exp.innerHTML = '';
            if (window.AgentDeliverableUI) exp.appendChild(window.AgentDeliverableUI.previewEl(d, {}));
        });
    };

    /* 任务型智能体切换：显式 agent_code 命中 Weline_Ai 目录时回合委托 executeAgent；
       空值 = 跟随角色（AgentEngine 路径），选择结果 localStorage 记忆 */
    AgentChatApp.prototype.onAgentChange = function () {
        this.agentCode = this.$agent ? this.$agent.value : '';
        try { localStorage.setItem('agent_chat_agent_code', this.agentCode); } catch (e) {}
        this.followSelectionToSession();
    };

    /* 选择变化 → 跟随会话（2026-12-23 用户裁决）：
       同一 (项目, 角色, 智能体) 有会话就打开最后一次，没有才新建。
       newChat 保留当前选择；想强制新开点菜单「新会话」。 */
    AgentChatApp.prototype.followSelectionToSession = function () {
        if (!this._selectionReady) return;
        var self = this;
        var roleId = parseInt(this.roleId, 10) || 0;
        var projectId = parseInt(this.projectId, 10) || 0;
        var agentCode = this.agentCode || '';
        var pick = null;
        (this._sessions || []).forEach(function (s) {
            if ((parseInt(s.role_id, 10) || 0) !== roleId) return;
            if ((parseInt(s.project_id, 10) || 0) !== projectId) return;
            if (s.channel && s.channel !== 'web') return;
            if (s.status && s.status !== 'active') return;
            if (agentCode && s.agent_code && String(s.agent_code) !== agentCode) return;
            if (!pick || (parseInt(s.updated_at, 10) || 0) > (parseInt(pick.updated_at, 10) || 0)) pick = s;
        });
        var target = pick ? (parseInt(pick.session_id, 10) || 0) : 0;
        if (target > 0) {
            if (target !== (parseInt(this.sessionId, 10) || 0)) this.openSession(target);
        } else {
            this.newChat();
        }
    };

    AgentChatApp.prototype.onRoleChange = function () {
        const r = this.roles.find(function (x) { return String(x.id) === this.$role.value; }.bind(this));
        const nextRoleId = r ? r.id : 0;
        const changed = nextRoleId !== this.roleId;
        this.roleId = nextRoleId;
        this.roleCode = r ? r.code : '';
        // 项目跟随角色（默认行为）：角色绑定了项目且与当前不同 → 项目选择器跟随切换。
        // 全局角色（project_id=0）无项目可跟随 → 保持用户当前项目上下文不动。
        if (r) this.followRoleProject(r);
        // 智能体跟随角色：手动绑定的任务型智能体在切换角色时回到「默认（跟随角色）」。
        // 不重置的话旧绑定覆盖新角色行为——用户点了角色但对话行为毫无变化。
        if (changed && this.agentCode) {
            this.agentCode = '';
            if (this.$agent) this.$agent.value = '';
            if (this.agentPicker && this.agentPicker._syncFromSelect) this.agentPicker._syncFromSelect();
            try { localStorage.removeItem('agent_chat_agent_code'); } catch (e) {}
        }
        this.renderWelcomeRole();
        // 切换角色 → 跟随该角色在当前项目的最后一次会话（没有则新建）
        if (changed) this.followSelectionToSession();
    };

    /* 项目跟随角色：角色 project_id>0 且 ≠ 当前项目 → 同步项目选择器。
       静默过滤角色列表（角色属目标项目必然幸存，不会反噬当前选择）；
       项目不在已加载列表（数据未就绪/已删除）→ 放弃跟随，不制造悬空状态。 */
    AgentChatApp.prototype.followRoleProject = function (role) {
        var rpid = parseInt(role.project_id, 10) || 0;
        if (rpid <= 0) return;   // 全局角色：无项目可跟随
        var cur = parseInt(this.projectId, 10) || 0;
        if (rpid === cur) return;
        var known = (this.projects || []).some(function (x) { return parseInt(x.id, 10) === rpid; });
        if (!known) return;
        this.projectId = rpid;
        if (this.$project) this.$project.value = String(rpid);
        if (this.projectPicker && this.projectPicker._syncFromSelect) this.projectPicker._syncFromSelect();
        this.applyRoleFilter({ silent: true });
    };

    /* 切换智能体 = 打开/新建该角色的会话（OPS switchAgent 对齐）：
       当前项目下该角色最近活跃的 web 会话优先；没有 → 新会话草稿（下次发送以该角色建会话） */
    AgentChatApp.prototype.switchToRoleSession = function (roleId) {
        var self = this;
        var projectId = this.projectId || 0;
        var pick = null;
        (this._sessions || []).forEach(function (s) {
            if (parseInt(s.role_id, 10) !== roleId) return;
            if ((parseInt(s.project_id, 10) || 0) !== projectId) return;
            if (s.channel && s.channel !== 'web') return;
            if (s.status && s.status !== 'active') return;
            if (!pick || (parseInt(s.updated_at, 10) || 0) > (parseInt(pick.updated_at, 10) || 0)) {
                pick = s;
            }
        });
        if (pick) {
            this.openSession(parseInt(pick.session_id, 10) || 0);
        } else {
            this.newChat();
        }
    };

    /* 职责边界拒绝 → 一键切换：根据 NEED_CAPABILITY 标记渲染切换按钮。
       目标 = 有治理权限的角色（优先同项目牵头人；否则通用助手 general）。
       点击直接走 switchToRoleSession（打开/新建该角色会话）。 */
    AgentChatApp.prototype.switchRoleOptionsForCapability = function (cap) {
        var self = this;
        var all = this.allRoles || this.roles || [];
        var pid = parseInt(this.projectId, 10) || 0;
        var govSkills = ['flow.canvas', 'role.manage', 'team.setup'];
        var hasGov = function (r) {
            var sk = r.skills;
            if (typeof sk === 'string') { try { sk = JSON.parse(sk); } catch (e) { sk = []; } }
            if (!Array.isArray(sk)) return false;
            return govSkills.some(function (g) { return sk.indexOf(g) !== -1; });
        };
        var gov = all.filter(hasGov);
        // 同项目牵头人优先
        var sameProject = gov.filter(function (r) { return (parseInt(r.project_id, 10) || 0) === pid && pid > 0; });
        var general = all.filter(function (r) { return (r.code || '') === 'general'; });
        var picks = [];
        if (sameProject.length) picks.push(sameProject[0]);
        gov.forEach(function (r) { if (picks.indexOf(r) === -1) picks.push(r); });
        general.forEach(function (r) { if (picks.indexOf(r) === -1) picks.push(r); });
        // 最多给 3 个，通用助手保底
        return picks.slice(0, 3);
    };

    AgentChatApp.prototype.renderCapabilitySwitch = function (host, cap, note) {
        if (!host) return;
        var self = this;
        var opts = this.switchRoleOptionsForCapability(cap);
        if (!opts.length) return;
        var bar = el('div', 'ac-cap-switch');
        var tip = el('div', 'ac-cap-tip', note || '该操作需要更高权限的助手，可一键切换：');
        bar.appendChild(tip);
        var row = el('div', 'ac-cap-btns');
        opts.forEach(function (r) {
            var rid = parseInt(r.role_id != null ? r.role_id : r.id, 10) || 0;
            if (rid <= 0) return;
            var name = r.name || r.code || ('#' + rid);
            var b = el('button', 'ac-cap-btn', '→ 切换到 ' + name);
            b.type = 'button';
            if ((r.code || '') === 'general') b.classList.add('ac-cap-btn-primary');
            b.addEventListener('click', function () {
                b.disabled = true;
                self.switchToRoleSession(rid);
            });
            row.appendChild(b);
        });
        bar.appendChild(row);
        host.appendChild(bar);
    };

    AgentChatApp.prototype.onModelChange = function () {
        var self = this;
        this._modelUserPicked = true;
        var prev = this.modelCode;
        var next = this.$model ? this.$model.value : '';
        if (!next || next === prev) {
            this.modelCode = next;
            return;
        }
        // 上下文守卫竞态重构（实测修复）：picker 一点击 select 即变，
        // 但守卫是异步的——决策未闭环前 session-config 回读/scan 重建等
        // 任何异步回写都会把 select 拨向别处，造成「取消后按钮仍显示目标模型」
        // 的失控脱同步。改为：先同步把 select 拨回 prev（切换未生效、UI 不撒谎），
        // 弹窗确认后才 applyModel。取消则无需任何动作（select 已是 prev）。
        // 守卫挂起期间再次改选：select 同样先回退，showCtxModal 会 stale-resolve
        // 旧弹窗并为新目标重开——全程 select 永不展示未确认的模型。
        if (this.$model) this.$model.value = prev;
        if (this.modelPicker && this.modelPicker._syncFromSelect) this.modelPicker._syncFromSelect();
        this.guardModelSwitch(prev, next).then(function (ok) {
            if (ok) self.applyModel(next);
        });
    };

    /* 应用模型选择：更新状态 + 持久化到会话 default_model_code（刷新后可恢复） */
    AgentChatApp.prototype.applyModel = function (code) {
        this.modelCode = code;
        if (this.$model) this.$model.value = code;
        if (this.modelPicker && this.modelPicker._syncFromSelect) this.modelPicker._syncFromSelect();
        if (this.sessionId) this.persistSessionConfig({ model_code: code });
    };

    /* 模型 code → 上下文 tokens：优先清单 ctx 字段，缺省解析 ctx_label（128K/1M） */
    AgentChatApp.prototype.modelCtxOf = function (code) {
        var m = (this.models || []).find(function (x) { return x && x.code === code; });
        if (m) {
            var n = parseInt(m.ctx, 10);
            if (n > 0) return n;
            var mm = String(m.ctx_label || '').match(/([\d.]+)\s*([KM])/i);
            if (mm) {
                return Math.round(parseFloat(mm[1]) * (mm[2].toUpperCase() === 'M' ? 1000000 : 1000));
            }
        }
        return 0;
    };

    AgentChatApp.prototype.modelLabelOf = function (code) {
        var m = (this.models || []).find(function (x) { return x && x.code === code; });
        return m ? (m.name || code) : (code || '—');
    };

    /* 切换模型前的上下文检查：true=放行。
       会话历史估算 tokens > 目标模型 ctx×0.5 → 弹三选框。
       compactModel=被切走的「之前模型」（压缩摘要优先用它）；
       targetModel=切换目标（小模型），原模型额度不足时服务端降级试它压缩。 */
    AgentChatApp.prototype.guardModelSwitch = function (prev, next) {
        var self = this;
        if (!this.sessionId || !next || next === prev) return Promise.resolve(true);
        return apiGet(this.apiBase + '/session-context?session_id=' + this.sessionId).then(function (res) {
            var d = (res && res.data) || {};
            var est = parseInt(d.est_tokens, 10) || 0;
            var newCtx = self.modelCtxOf(next);
            if (!est || !newCtx) return true;   // fail-open：拿不到数据不阻塞切换
            var limit = Math.floor(newCtx * 0.5);
            if (est <= limit) return true;
            return self.showCtxModal({
                used: est,
                target: self.modelLabelOf(next),
                limit: limit,
                ctx: newCtx,
                over: est > newCtx,
                compactModel: d.model_code || prev,
                targetModel: next,
            });
        }).catch(function () { return true; });
    };

    /* ---------- 切换模型·上下文超限弹窗（OPS #ctx-modal 对齐） ---------- */

    AgentChatApp.prototype.fmtCtxNum = function (n) {
        n = parseInt(n, 10) || 0;
        if (n >= 1000000) return (n / 1000000).toFixed(2).replace(/0+$/, '').replace(/\.$/, '') + 'M';
        if (n >= 1000) return Math.round(n / 1000) + 'K';
        return String(n);
    };

    AgentChatApp.prototype.showCtxModal = function (info) {
        var self = this;
        return new Promise(function (resolve) {
            if (self._ctxResolver) self._ctxResolver(false);   // 上一个检查还挂着 → 视为取消，避免悬挂
            self._ctxInfo = info;
            self._ctxResolver = resolve;
            self.$ctxInfo.innerHTML =
                '当前会话上下文约 <span class="num">' + self.fmtCtxNum(info.used) + '</span> tokens，' +
                '目标模型 <b>' + escapeHtmlLocal(info.target) + '</b> 上下文约 <span class="num">' + self.fmtCtxNum(info.ctx) + '</span> tokens。' +
                '历史建议不超过其一半（<span class="num">' + self.fmtCtxNum(info.limit) + '</span>），' +
                '否则本轮输入/输出空间会被挤占' + (info.over ? '，当前已超出模型总容量' : '') + '。' +
                '可先用当前模型把历史压缩到目标预算内再切换' +
                '（当前模型额度不足时会自动尝试用目标模型压缩）。';
            self.$ctxErr.textContent = '';
            if (self.$ctxCompact) self.$ctxCompact.disabled = !info.compactModel;
            if (self.$ctxModal) self.$ctxModal.hidden = false;
        });
    };

    AgentChatApp.prototype.closeCtxModal = function (result) {
        if (this.$ctxModal) this.$ctxModal.hidden = true;
        this._ctxInfo = null;
        var r = this._ctxResolver;
        this._ctxResolver = null;
        if (r) r(!!result);
    };

    /* 「先压缩再切换」：POST /compact 带原模型+目标小模型降级链；
       成功（含 skipped）→ 应用切换并刷新会话；失败 → 弹窗保留可改选 */
    AgentChatApp.prototype.onCtxCompactClick = function () {
        var self = this;
        var info = this._ctxInfo;
        if (!info) { this.closeCtxModal(false); return; }
        if (this.$ctxCompact) this.$ctxCompact.disabled = true;
        if (this.$ctxErr) this.$ctxErr.textContent = '正在用当前模型压缩上下文…';
        apiPost(this.apiBase + '/compact', {
            session_id: this.sessionId,
            target_context: info.ctx,
            model_code: info.compactModel || '',
            target_model_code: info.targetModel || '',
        }).then(function (res) {
            if (res && res.success) {
                var skipped = !!(res.skipped || (res.data && res.data.skipped));
                if (self.$ctxErr) self.$ctxErr.textContent = skipped ? '历史较短无需压缩，继续切换。' : '';
                self.closeCtxModal(true);
                // 压缩改写了历史 → 刷新消息列表；preserveModel 防止
                // session-config 回读在 persist 落定前把下拉拨回旧模型
                if (self.sessionId) {
                    self.openSession(self.sessionId, { preserveModel: true });
                }
                return;
            }
            if (self.$ctxErr) self.$ctxErr.textContent = '压缩失败：' + ((res && res.msg) || '未知错误');
            if (self.$ctxCompact) self.$ctxCompact.disabled = false;
        }).catch(function () {
            if (self.$ctxErr) self.$ctxErr.textContent = '压缩失败：网络错误';
            if (self.$ctxCompact) self.$ctxCompact.disabled = false;
        });
    };

    // 扫描本地/内网供应商并刷新模型清单（POST /scan-providers）
    AgentChatApp.prototype.scanProviders = function () {
        var self = this;
        var btn = this.$modelRefresh;
        if (btn) {
            btn.disabled = true;
            btn.classList.add('ac-spin');
        }
        var done = function () {
            if (btn) {
                btn.disabled = false;
                btn.classList.remove('ac-spin');
            }
        };
        // 30s 超时兜底：供应商扫描可能 hang，按钮不能永久 disabled
        var timeout = new Promise(function (_, reject) {
            setTimeout(function () { reject(new Error('scan timeout')); }, 30000);
        });
        Promise.race([apiPost(this.apiBase + '/scan-providers', {}), timeout]).then(function (res) {
            done();
            var data = (res && res.data) || {};
            if (!res || !res.success || !Array.isArray(data.models)) {
                // BUG-26：扫描失败/响应异常不得静默——用户等了又等没有任何说法是最差体验
                notify('模型扫描未返回有效目录' + ((res && res.msg) ? ('：' + res.msg) : '（服务无响应或格式异常）'), 'error');
                return;
            }
            var prev = self.modelCode;
            self.models = data.models;
            if (self.$model) {
                self.fillSelect(self.$model, self.models, 'name', 'code', 'modelCode');
                self.decorateModelOptions();
                var still = self.models.some(function (m) { return m && m.code === prev; });
                if (still && prev) {
                    self.$model.value = prev;
                    self.modelCode = prev;
                }
                if (self.modelPicker) self.modelPicker.refresh(self.models);
            }
            var added = (data.scan || []).filter(function (r) { return r && (r.ok || r.registered || r.models); }).length;
            if (btn) {
                btn.title = '扫描完成：' + self.models.length + ' 个模型' + (added ? '，' + added + ' 个供应商有收获' : '');
            }
            // BUG-26：成功必须有用户可见反馈——此前仅改 title（hover 才见），
            // 用户在 1-30s 等待期零感知、完成后零确认，按钮如同哑弹
            notify('模型扫描完成：共 ' + self.models.length + ' 个模型' + (added ? '，' + added + '/' + (data.scan || []).length + ' 个供应商有收获' : ''), 'success');
        }).catch(function (err) {
            done();
            if (err && err.message === 'scan timeout') {
                notify('模型扫描超时（30s），已恢复按钮，可稍后重试');
            } else {
                notify('模型扫描失败：' + (err && err.message ? err.message : '网络或服务异常'), 'error');
            }
        });
    };

    AgentChatApp.prototype.onKeydown = function (e) {
        // 弹层打开时：上下选择 / Enter 确认 / Esc 关闭
        const openPopup = this.anyPopupOpen();
        if (openPopup === 'slash') {
            const items = this.$slashList.querySelectorAll('.ac-popup-item');
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                this._slashIndex = (this._slashIndex + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length;
                this.highlightPopupItem(this.$slashList, this._slashIndex);
                return;
            }
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                this.execSlashIndex(this._slashIndex);
                return;
            }
            if (e.key === 'Escape') { this.hideAllPopups(); e.preventDefault(); return; }
            if (e.key === 'Tab') { e.preventDefault(); this.execSlashIndex(this._slashIndex); return; }
        }
        if (openPopup === 'mention') {
            const items = this.$mentionList.querySelectorAll('.ac-popup-item');
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                this._mentionIndex = (this._mentionIndex + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % Math.max(items.length, 1);
                this.highlightPopupItem(this.$mentionList, this._mentionIndex);
                return;
            }
            if (e.key === 'Enter' && !e.shiftKey && items.length) {
                e.preventDefault();
                this.execMentionIndex(this._mentionIndex);
                return;
            }
            if (e.key === 'Escape') { this.hideAllPopups(); e.preventDefault(); return; }
        }
        // Enter 发送 / Shift+Enter 换行（弹层内的 Enter 选择上方已处理）
        if (e.key === 'Enter' && !e.shiftKey && !this.sending) {
            e.preventDefault();
            this.send();
        }
    };

    AgentChatApp.prototype.onInput = function () {
        this.autosize();
        this.detectSlashOrMention();
        this.updateSendState();
    };

    /* 发送键可用态：空输入且无图片时禁用（sending 期间保持禁用，由 stop 接管）。
       禁用原因进 tooltip：区分「本会话回合中」「他会话回合中（附会话名）」「空输入」 */
    AgentChatApp.prototype.updateSendState = function () {
        if (!this.$send) return;
        var hasText = (this.$input && this.$input.value || '').trim().length > 0;
        var hasImages = !!(this.pendingImages && this.pendingImages.length);
        this.$send.disabled = !!(this.sending || (!hasText && !hasImages));
        if (this.sending) {
            if (this._turnVisible()) {
                this.$send.title = '回复生成中…';
            } else {
                var bound = parseInt(this._turnSid || this._turnOriginSid, 10) || 0;
                var s = bound ? (this._sessions || []).find(function (x) {
                    return parseInt(x.session_id, 10) === bound;
                }) : null;
                var t = s && s.title ? String(s.title) : '';
                var label = t ? '「' + (t.length > 20 ? t.slice(0, 20) + '…' : t) + '」' : '';
                this.$send.title = (label ? '会话' + label : '另一会话') + '回合进行中，完成后即可发送';
            }
        } else {
            this.$send.title = '';
        }
    };

    /* ---------- 弹层通用 ---------- */

    AgentChatApp.prototype.anyPopupOpen = function () {
        if (this.$slashMenu && !this.$slashMenu.hidden) return 'slash';
        if (this.$mentionMenu && !this.$mentionMenu.hidden) return 'mention';
        if (this.$workModeMenu && !this.$workModeMenu.hidden) return 'workmode';
        if (this.$kbMenu && !this.$kbMenu.hidden) return 'kb';
        return null;
    };

    AgentChatApp.prototype.hideAllPopups = function () {
        [this.$slashMenu, this.$mentionMenu, this.$workModeMenu, this.$kbMenu].forEach(function (m) {
            if (m) m.hidden = true;
        });
        this._mentionStep = 'tree';
        this._mentionModeTarget = null;
        const dyn = document.getElementById('agentSessionOpsMenu');
        if (dyn) dyn.hidden = true;
    };

    AgentChatApp.prototype.onDocClick = function (e) {
        // 任务面板：点击面板/按钮之外收起（按钮自身点击走 toggle，不受影响）
        if (this.$tasksPanel && !this.$tasksPanel.hidden
            && e.target.closest && !e.target.closest('#agentTasksPanel, #agentTasksBtn')) {
            this.closeTasksPanel();
        }
        // 协作面板与任务面板同一口径：点击面板/按钮之外收起
        if (this.$collabPanel && !this.$collabPanel.hidden
            && e.target.closest && !e.target.closest('#agentCollabPanel, #agentCollabBtn')) {
            this.closeCollabPanel();
        }
        // 产物面板同口径
        if (this.$dlvPanel && !this.$dlvPanel.hidden
            && e.target.closest && !e.target.closest('#agentDlvPanel, #agentDlvBtn')) {
            this.closeDlvPanel();
        }
        // .ac-send 在白名单（2026-11-26 PM 验收缺陷）：/wm /kb 斜杠命令在发送按钮点击里开弹层，
        // 同一 click 冒泡到 document 又立即 hideAllPopups——弹层永远闪开即关、斜杠路径实质断头。
        // 发送正常消息时输入清空会触发弹层逻辑自行收起，白名单无副作用。
        if (!e.target.closest || !e.target.closest('.ac-popup, .ac-mode-chip, .ac-icon-btn, .ac-tier-chip, .ac-send')) {
            this.hideAllPopups();
        }
    };

    /* BUG-106（2026-11-30 实证）：右缘锚点（KB 绑定/工作模式等在顶栏右侧）按
       anchor.left 定位直接溢出视口——KB 弹层 rect.right=1570 > vw=1512，「保存」
       按钮被裁到屏外不可点、行内容右半被裁。钳制与 @提及弹层同口径：弹层右缘
       不超 vw-8；hidden 时 offsetWidth=0 退化用 max-width 340 兜底估算。 */
    AgentChatApp.prototype.positionPopup = function (popup, anchor) {
        if (!popup || !anchor) return;
        const ar = anchor.getBoundingClientRect();
        popup.style.position = 'fixed';
        // 测量准备（BUG-141）：所有调用点都是「先定位后 unhide」，
        // hidden 元素 offsetHeight=0 会让翻转判定恒失效——先解除 hidden 再量（调用方随后 unhide 幂等无副作用）
        if (popup.hidden) popup.hidden = false;
        var mw = popup.offsetWidth || Math.min(340, window.innerWidth - 16);
        var maxLeft = Math.max(8, window.innerWidth - mw - 8);
        popup.style.left = Math.max(8, Math.min(ar.left, maxLeft)) + 'px';
        // 垂直翻转（BUG-141）：恒 top=anchor.bottom 时，输入区贴底的窄/矮视口下弹层必然出屏。
        // 下方空间不足且上方更宽时翻转到锚点上方（与 showMentionMenu 同语义）。
        var mh = popup.offsetHeight || 0;
        var gap = 6;
        var spaceBelow = window.innerHeight - ar.bottom - gap - 8;
        var spaceAbove = ar.top - gap - 8;
        if (mh > 0 && spaceBelow < mh && spaceAbove > spaceBelow) {
            popup.style.top = 'auto';
            popup.style.bottom = (window.innerHeight - ar.top + gap) + 'px';
            // 翻转后若高度仍超上方空间，限高滚动（防极端矮屏再出屏）
            if (mh > spaceAbove) {
                popup.style.maxHeight = Math.max(120, spaceAbove) + 'px';
                popup.style.overflowY = 'auto';
            }
        } else {
            popup.style.top = (ar.bottom + gap) + 'px';
            popup.style.bottom = 'auto';
            popup.style.maxHeight = '';
            popup.style.overflowY = '';
        }
    };

    /* @提及弹层：固定在输入框正上方（bottom 锚定，树展开变高时向上生长不遮挡输入框）；
       上方空间不足时回退到输入框下方。弹层此前只 unhide 不定位，absolute 落到左上角。 */
    AgentChatApp.prototype.showMentionMenu = function () {
        var menu = this.$mentionMenu;
        if (!menu) return;
        menu.hidden = false;
        var ta = this.$input;
        if (!ta) return;
        var ar = ta.getBoundingClientRect();
        var mh = menu.offsetHeight || 0;
        var mw = menu.offsetWidth || 0;
        menu.style.position = 'fixed';
        menu.style.left = Math.max(8, Math.min(ar.left, window.innerWidth - mw - 8)) + 'px';
        var gap = 6;
        var spaceAbove = ar.top - gap - 8;
        var spaceBelow = window.innerHeight - ar.bottom - gap - 8;
        if (mh > 0 && spaceAbove < mh && spaceBelow > spaceAbove) {
            menu.style.top = (ar.bottom + gap) + 'px';
            menu.style.bottom = 'auto';
        } else {
            menu.style.bottom = (window.innerHeight - ar.top + gap) + 'px';
            menu.style.top = 'auto';
        }
    };

    AgentChatApp.prototype.highlightPopupItem = function (list, idx) {
        const items = list.querySelectorAll('.ac-popup-item');
        items.forEach(function (it, i) { it.classList.toggle('sel', i === idx); });
        if (items[idx]) items[idx].scrollIntoView({ block: 'nearest' });
    };

    /* ---------- 斜杠命令 ---------- */

    AgentChatApp.prototype.SLASH_COMMANDS = function () {
        return [
            { cmd: '/new', desc: '新会话', icon: '＋' },
            { cmd: '/clear', desc: '清空当前会话历史', icon: '🧹' },
            { cmd: '/export', desc: '导出会话为 Markdown', icon: '⤓' },
            { cmd: '/compact', desc: '压缩会话历史（摘要+最近消息）', icon: '🗜' },
            { cmd: '/rewind', desc: '回退最后一轮对话', icon: '⏪' },
            { cmd: '/fork', desc: '分叉当前会话', icon: '⑂' },
            { cmd: '/archive', desc: '归档当前会话', icon: '🗄' },
            { cmd: '/wm', desc: '切换工作模式', icon: '◆' },
            { cmd: '/tier', desc: '切换执行档位 ask/plan/code', icon: '⚡' },
            { cmd: '/kb', desc: '绑定/解绑项目知识库', icon: '📚' },
            { cmd: '/usage', desc: '查看本会话用量', icon: '📊' },
            { cmd: '/model', desc: '聚焦模型选择器', icon: '🧠' },
            { cmd: '/detached', desc: '脱壳执行：/detached <消息>（客户端 worker）', icon: '⚡' },
            { cmd: '/help', desc: '显示命令列表', icon: '?' },
        ];
    };

    AgentChatApp.prototype.detectSlashOrMention = function () {
        const ta = this.$input;
        const pos = ta.selectionStart || 0;
        const text = ta.value;

        // 斜杠命令：仅当输入以 / 开头且无空格（或 /cmd 前缀匹配中）
        if (pos > 0 && text[0] === '/') {
            const upto = text.slice(0, pos);
            if (!/\s/.test(upto)) {
                const q = upto.slice(1).toLowerCase();
                const matches = this.SLASH_COMMANDS().filter(function (c) {
                    return c.cmd.slice(1).toLowerCase().indexOf(q) === 0;
                });
                if (matches.length) {
                    // BUG-327（2026-12-03 R203）：slash 命中即 return，下方 mention
                    // 隐藏链永不执行——此前已开的 @ 弹层永久滞留与 slash 弹层叠影
                    // （实测：@ 打开组织树后直接改输 /，组织树 36 项罩在 slash 面板
                    // 原位，z-index 同为 80 后开者被压底不可见）。弹层互斥是协议级
                    // 语义：任何一支决定开自己的弹层前必须先闭他者，不能依赖
                    // 「正常输入顺序不会叠加」的侥幸。
                    if (this.$mentionMenu) this.$mentionMenu.hidden = true;
                    if (this.$workModeMenu) this.$workModeMenu.hidden = true;
                    if (this.$kbMenu) this.$kbMenu.hidden = true;
                    this._mentionStep = 'tree';
                    this._mentionModeTarget = null;
                    this._slashIndex = Math.min(this._slashIndex, matches.length - 1);
                    this.renderSlashMenu(matches);
                    this.positionPopup(this.$slashMenu, ta);
                    this.$slashMenu.hidden = false;
                    return;
                }
            }
        }
        if (this.$slashMenu) this.$slashMenu.hidden = true;

        // @提及：光标前最近的 @token（@ 后非空白）
        const before = text.slice(0, pos);
        const m = /@([A-Za-z0-9_\-\u4e00-\u9fff.]*)$/.exec(before);
        if (m && m.index >= 0) {
            // 避免邮箱等：@ 前必须是行首或空白/标点
            const prev = m.index > 0 ? before[m.index - 1] : ' ';
            if (/\s|^|[，。；：、（(\[【"'‘“]/.test(prev) || m.index === 0) {
                this._mentionQuery = m[1];
                this._mentionStart = m.index;
                this.loadMentionCandidates();
                return;
            }
        }
        if (this.$mentionMenu) this.$mentionMenu.hidden = true;
        this._mentionQuery = null;
        // @token 失配（删光/移开光标）= 提及会话结束：mode 步骤一并复位，
        // 否则重输 @ 只显示过期目标的派单按钮而非候选树（浏览器实测暴露）
        this._mentionStep = 'tree';
        this._mentionModeTarget = null;
        this._mentionSearchToggled = {};
    };

    AgentChatApp.prototype.renderSlashMenu = function (matches) {
        this._slashMatches = matches;
        this.$slashList.innerHTML = '';
        matches.forEach(function (c, i) {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'ac-popup-item' + (i === this._slashIndex ? ' sel' : '');
            b.innerHTML = '<span class="ac-popup-icon">' + c.icon + '</span><code style="font:12px var(--ac-mono)">' + c.cmd + '</code>'
                + '<span class="ac-popup-sub">' + escapeHtmlLocal(c.desc) + '</span>';
            b.dataset.idx = i;
            this.$slashList.appendChild(b);
        }.bind(this));
    };

    AgentChatApp.prototype.onSlashPick = function (e) {
        const item = e.target.closest('.ac-popup-item');
        if (!item) return;
        this.execSlashIndex(parseInt(item.dataset.idx, 10) || 0);
    };

    AgentChatApp.prototype.execSlashIndex = function (idx) {
        const matches = this._slashMatches || [];
        const cmd = matches[idx];
        if (!cmd) return;
        this.$input.value = cmd.cmd + ' ';
        this.$input.focus();
        this.$input.setSelectionRange(this.$input.value.length, this.$input.value.length);
        this.hideAllPopups();
        this._slashIndex = 0;
        this.autosize();
        // 程序化写入后同步发送按钮视觉（paste/autofill 之外的盲区）
        this.updateSendState();
    };

    /* ---------- @提及（树形：组织/项目/角色/智能体实例 + 排队/打断/引导模式） ---------- */

    AgentChatApp.prototype.MENTION_MODES = function () {
        return [
            { key: 'queue',     label: '⏳ 排队',   desc: '等它做完当前工作再处理' },
            { key: 'interrupt', label: '⚡ 直接打断', desc: '中止当前工作，立即处理（留痕）' },
            { key: 'guide',     label: '🧭 引导',   desc: '引导语写入实例会话，不立即执行' },
            { key: '',          label: '✕ 取消',   desc: '不提及，继续输入' },
        ];
    };

    AgentChatApp.prototype.loadMentionCandidates = function () {
        var self = this;
        if (this._mentionTreeData === null) {
            // 失败不置空对象：保持 null，下次 @ 再试（区分「未加载」与「加载失败」）；
            // 3s 重试间隔防止连续击键打爆接口
            var now = Date.now();
            if (this._mentionRetryAt && now - this._mentionRetryAt < 3000) {
                this.renderMentionMenu();
                return;
            }
            apiGet(this.apiBase + '/mention-tree?project_id=' + (this.projectId || 0)).then(function (res) {
                self._mentionTreeData = (res && res.success && res.data) ? res.data : { projects: [], orgs: [], kb: [], files: [] };
                self._mentionTree = null;
                self.renderMentionMenu();
            }).catch(function () {
                self._mentionTreeData = null;
                self._mentionRetryAt = Date.now();
                self._mentionTree = null;
                self.renderMentionMenu();
            });
        } else {
            this.renderMentionMenu();
        }
    };

    /* mention-tree API 数据 → 渲染节点（nid 唯一，供展开态/键盘导航/点选映射） */
    AgentChatApp.prototype.buildMentionTree = function () {
        var d = this._mentionTreeData || {};
        var curPid = this.projectId || 0;
        var self = this;

        function agentNode(a, projectId) {
            return {
                kind: 'agent',
                nid: 'ag' + projectId + '_' + (a.role_id || 0) + '_' + (a.code || ''),
                code: a.code || '', label: a.label || a.code || '',
                sub: a.sub || '', role_id: a.role_id || 0, project_id: projectId || 0,
                is_leader: !!a.is_leader, status: a.status || 'offline',
            };
        }
        function roleNode(r, projectId, nidPrefix) {
            var n = {
                kind: 'role',
                nid: nidPrefix + 'r' + (r.id || 0),
                role_id: r.id || 0, label: r.label || '', key: r.key || '',
                agent_code: r.agent_code || '', project_id: projectId || 0,
                parent_role_id: r.parent_role_id || 0,
                instances: (r.instances || []).map(function (a) { return agentNode(a, projectId); }),
            };
            return n;
        }
        /* 项目内角色树形化：平铺 roles 按 parent_role_id 嵌套（leader 在上、下属 children），
           成环/孤儿兜底为根，保证全部角色可达 */
        function nestRoles(flat) {
            var byId = {}, roots = [], childMap = {};
            flat.forEach(function (r) { byId[r.role_id] = r; });
            flat.forEach(function (r) {
                var pid = r.parent_role_id | 0;
                var p = pid > 0 ? byId[pid] : null;
                if (p && p !== r) {
                    (childMap[pid] = childMap[pid] || []).push(r);
                } else {
                    roots.push(r);
                }
            });
            var placed = {};
            (function mark(list) {
                list.forEach(function (n) {
                    if (placed[n.role_id]) return;
                    placed[n.role_id] = 1;
                    mark(childMap[n.role_id] || []);
                });
            })(roots);
            flat.forEach(function (r) {
                if (!placed[r.role_id]) { roots.push(r); placed[r.role_id] = 1; }
            });
            function attach(n, path) {
                path = path || {};
                if (path[n.role_id]) { n.children = []; return n; }
                path[n.role_id] = 1;
                n.children = (childMap[n.role_id] || []).map(function (c) { return attach(c, path); });
                delete path[n.role_id];
                return n;
            }
            return roots.map(function (r) { return attach(r, {}); });
        }
        function orgNode(r) {
            var n = roleNode(r, curPid, 'o' + (r.id || 0) + '_x_');
            n.nid = 'o' + (r.id || 0);
            n.is_org = true;
            n.children = (r.children || []).map(orgNode);
            return n;
        }

        var groups = [
            { key: 'org',     label: '组织',   icon: '🏢', nodes: (d.orgs || []).map(orgNode) },
            {
                key: 'project', label: '项目', icon: '🗂',
                nodes: (d.projects || []).map(function (p) {
                    return {
                        kind: 'project', nid: 'p' + (p.id || 0),
                        id: p.id || 0, label: p.label || '', sub: p.sub || '',
                        roles: nestRoles((p.roles || []).map(function (r) { return roleNode(r, p.id || 0, 'pr' + (p.id || 0) + '_'); })),
                    };
                }),
            },
            { key: 'kb',   label: '知识库', icon: '📚', nodes: (d.kb || []).map(function (k) { return { kind: 'kb', nid: 'kb' + k.id, id: k.id, label: k.label, sub: k.sub }; }) },
            { key: 'file', label: '文件',   icon: '📄', nodes: (d.files || []).map(function (f) { return { kind: 'file', nid: 'f' + f.id, id: f.id, label: f.label, sub: f.sub }; }) },
            { key: 'dlv',  label: '产出物', icon: '📦', nodes: (d.deliverables || []).map(function (x) { return { kind: 'deliverable', nid: 'dlv' + x.id, id: x.id, label: x.label, sub: x.sub }; }) },
        ];
        return groups;
    };

    /* 节点 → mention 载荷（随消息发送；role/agent 带 delivery） */
    AgentChatApp.prototype.nodeMention = function (n, delivery) {
        if (n.kind === 'kb') return { type: 'kb', id: n.id, label: n.label };
        if (n.kind === 'file') return { type: 'file', id: n.id, label: n.label };
        // REQ-076：产出物=纯上下文引用（同 kb/file），后端注入正文截断
        if (n.kind === 'deliverable') return { type: 'deliverable', id: n.id, label: n.label };
        // 项目=纯上下文引用（同 kb/file 非派单目标）：点选即提及，不走派单模式二步
        if (n.kind === 'project') return { type: 'project', id: n.id, project_id: n.id, label: n.label };
        if (n.kind === 'agent') {
            return { type: 'agent', code: n.code, role_id: n.role_id, project_id: n.project_id, label: n.label, delivery: delivery || '' };
        }
        if (n.kind === 'role') {
            return { type: 'role', id: n.role_id, role_id: n.role_id, project_id: n.project_id, label: n.label, delivery: delivery || '' };
        }
        return null;
    };

    AgentChatApp.prototype.nodeSearchText = function (n) {
        return ((n.label || '') + ' ' + (n.key || '') + ' ' + (n.code || '') + ' ' + (n.sub || '') + ' ' + (n.agent_code || '')).toLowerCase();
    };

    /* 递归：q 命中自身或任一后代 → 保留该分支（祖先强制展开） */
    AgentChatApp.prototype.mentionNodeVisible = function (n, q) {
        if (q === '') return true;
        if (this.nodeSearchText(n).indexOf(q) >= 0) return true;
        var kids = [];
        if (n.children) kids = kids.concat(n.children);
        if (n.roles) kids = kids.concat(n.roles);
        if (n.instances) kids = kids.concat(n.instances);
        for (var i = 0; i < kids.length; i++) {
            if (this.mentionNodeVisible(kids[i], q)) return true;
        }
        return false;
    };

    AgentChatApp.prototype.mentionSelfMatch = function (n, q) {
        return q !== '' && this.nodeSearchText(n).indexOf(q) >= 0;
    };

    /* 搜索态展开逻辑（2026-11-26 层级搜索修正）：
       - 非搜索：用户手动展开态
       - 搜索态用户点过箭头：以用户为准（_mentionSearchToggled）
       - 搜索态默认：命中路径（自身或后代命中）展开——自身命中的节点展开一层露直接下级
         （下级本身不命中则保持收起，可手动再点）；仅因祖先命中而级联可见的节点收起 */
    AgentChatApp.prototype.mentionNodeOpen = function (n, q) {
        if (q === '') return !!this._mentionExpanded[n.nid];
        var t = this._mentionSearchToggled || {};
        if (Object.prototype.hasOwnProperty.call(t, n.nid)) return !!t[n.nid];
        return this.mentionNodeVisible(n, q);
    };

    AgentChatApp.prototype.renderMentionMenu = function () {
        if (!this.$mentionList || this._mentionQuery === null) return;
        var q = (this._mentionQuery || '').toLowerCase();
        var self = this;
        this.$mentionList.innerHTML = '';
        this._mentionFiltered = [];

        // 模式选择步骤
        if (this._mentionStep === 'mode' && this._mentionModeTarget) {
            this.$mentionHead.textContent = '派单方式 · ' + (this._mentionModeTarget.label || '');
            this.showMentionMenu();
            var modes = this.MENTION_MODES();
            modes.forEach(function (mo, i) {
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'ac-popup-item' + (i === 0 ? ' sel' : '');
                b.innerHTML = '<span class="ac-popup-icon">' + mo.label.split(' ')[0] + '</span>'
                    + escapeHtmlLocal(mo.label.split(' ').slice(1).join(' ') || mo.label)
                    + '<span class="ac-popup-sub">' + escapeHtmlLocal(mo.desc) + '</span>';
                b.dataset.act = 'mode';
                b.dataset.mode = mo.key;
                self.$mentionList.appendChild(b);
                self._mentionFiltered.push(b);
            });
            this._mentionIndex = 0;
            return;
        }

        this._mentionStep = 'tree';
        this.$mentionHead.textContent = '提及（组织 / 项目 / 角色 / 智能体 / 知识库 / 文件 / 产出物）';

        var tree = this._mentionTree || this.buildMentionTree();
        this._mentionTree = tree;
        var STATUS_ZH = { idle: '空闲', busy: '工作中', offline: '未启动' };
        var anyNode = false;

        function leafRow(n, depth, extraSub) {
            var m = self.nodeMention(n, '');
            if (!m) return '';
            var sub = extraSub || n.sub || '';
            if (n.kind === 'agent') {
                // leader 裸词中文（2026-11-26 PM 验收）；label 后端已带「·牵头」后缀时 sub 不再重复牵头字样
                var srcLabel = n.is_leader ? ((n.label || '').indexOf('牵头') >= 0 ? '' : '牵头') : (n.sub || '');
                sub = (srcLabel ? srcLabel + ' · ' : '') + (STATUS_ZH[n.status] || n.status || '');
            } else if (n.kind === 'role') {
                sub = (n.key || '') + ' · ' + (n.instances || []).length + ' 智能体';
            }
            var icon = n.kind === 'agent' ? '🤖' : n.kind === 'role' ? '🎭' : n.kind === 'kb' ? '📚' : n.kind === 'deliverable' ? '📦' : '📄';
            return '<div class="ac-popup-item ac-mleaf" data-act="pick" data-nid="' + escapeHtmlLocal(n.nid) + '"'
                + ' style="padding-left:' + (10 + depth * 16) + 'px">'
                + '<span class="ac-popup-icon">' + icon + '</span>'
                + escapeHtmlLocal(n.label || '')
                + (sub ? '<span class="ac-popup-sub">' + escapeHtmlLocal(sub) + '</span>' : '')
                + '</div>';
        }

        function roleHtml(n, depth, q, am) {
            // am=祖先自身命中：级联可见（搜项目名可下钻选其下角色/智能体，2026-11-26）
            if (!am && !self.mentionNodeVisible(n, q)) return '';
            var open = self.mentionNodeOpen(n, q);
            var childAm = am || self.mentionSelfMatch(n, q);
            var hasKids = (n.instances || []).length > 0 || (n.children || []).length > 0;
            var toggle = hasKids ? '<span class="ac-mtoggle" data-act="toggle" data-nid="' + escapeHtmlLocal(n.nid) + '">' + (open ? '▾' : '▸') + '</span>' : '<span class="ac-mtoggle"></span>';
            var m = self.nodeMention(n, '');
            var sub = (n.key || '') + ((n.instances || []).length ? ' · ' + n.instances.length + ' 智能体' : '');
            var curRid = parseInt(self.roleId, 10) || 0;
            if (curRid > 0 && (n.role_id | 0) === curRid) sub += ' · 当前';
            var html = '<div class="ac-mnode' + (m ? ' ac-popup-item' : '') + '" data-act="' + (m ? 'pickrole' : 'toggle') + '" data-nid="' + escapeHtmlLocal(n.nid) + '"'
                + ' style="padding-left:' + (10 + depth * 16) + 'px">'
                + toggle
                + '<span class="ac-popup-icon">' + (n.is_org ? '🏢' : '🎭') + '</span>'
                + escapeHtmlLocal(n.label || '')
                + (sub ? '<span class="ac-popup-sub">' + escapeHtmlLocal(sub) + '</span>' : '')
                + '</div>';
            if (open && hasKids) {
                html += '<div class="ac-mchildren">';
                (n.children || []).forEach(function (c) {
                    html += orgHtml(c, depth + 1, q, childAm);
                });
                (n.instances || []).forEach(function (a) {
                    if (childAm || self.mentionNodeVisible(a, q)) html += leafRow(a, depth + 1);
                });
                html += '</div>';
            }
            return html;
        }

        function orgHtml(n, depth, q, am) { return roleHtml(n, depth, q, am); }

        function projectHtml(p, depth, q, am) {
            if (!am && !self.mentionNodeVisible(p, q)) return '';
            var open = self.mentionNodeOpen(p, q);
            var childAm = am || self.mentionSelfMatch(p, q);
            var toggle = '<span class="ac-mtoggle" data-act="toggle" data-nid="' + escapeHtmlLocal(p.nid) + '">' + (open ? '▾' : '▸') + '</span>';
            var psub = p.sub || '';
            if (self.projectId > 0 && (p.id | 0) === (self.projectId | 0)) {
                psub = (psub ? psub + ' · ' : '') + '当前';
            }
            // 项目行可点选（纯上下文提及，非派单目标）；箭头专职展开/收起
            var html = '<div class="ac-mnode ac-popup-item" data-act="pickproject" data-nid="' + escapeHtmlLocal(p.nid) + '"'
                + ' style="padding-left:' + (10 + depth * 16) + 'px">'
                + toggle + '<span class="ac-popup-icon">🗂</span>' + escapeHtmlLocal(p.label || '')
                + (psub ? '<span class="ac-popup-sub">' + escapeHtmlLocal(psub) + '</span>' : '')
                + '</div>';
            if (open) {
                html += '<div class="ac-mchildren">';
                (p.roles || []).forEach(function (r) {
                    html += roleHtml(r, depth + 1, q, childAm);
                });
                html += '</div>';
            }
            return html;
        }

        tree.forEach(function (g) {
            if (!g.nodes || !g.nodes.length) return;
            // 组内是否有可见节点
            var visible = g.nodes.some(function (n) { return self.mentionNodeVisible(n, q); });
            if (!visible) return;
            anyNode = true;
            var gNid = 'grp_' + g.key;
            var gOpen;
            if (q !== '') {
                // 搜索态默认展开，用户点过组头箭头则尊重手动收起
                var st = self._mentionSearchToggled || {};
                gOpen = Object.prototype.hasOwnProperty.call(st, gNid) ? !!st[gNid] : true;
            } else {
                gOpen = self.mentionNodeOpen({ nid: gNid }, '');
            }
            var head = document.createElement('div');
            head.className = 'ac-mgroup';
            head.innerHTML = '<span data-act="group" data-nid="grp_' + g.key + '" style="cursor:pointer">'
                + (gOpen ? '▾' : '▸') + ' ' + g.icon + ' ' + escapeHtmlLocal(g.label) + ' (' + g.nodes.length + ')</span>';
            self.$mentionList.appendChild(head);
            if (gOpen) {
                var wrap = document.createElement('div');
                var html = '';
                g.nodes.forEach(function (n) {
                    if (g.key === 'project') html += projectHtml(n, 0, q);
                    else if (g.key === 'org') html += orgHtml(n, 0, q);
                    else if (self.mentionNodeVisible(n, q)) html += leafRow(n, 0);
                });
                wrap.innerHTML = html;
                // 收集可点选项（pick 叶子 + pickrole 角色行 + pickproject 项目行）
                wrap.querySelectorAll('[data-act="pick"], [data-act="pickrole"], [data-act="pickproject"]').forEach(function (el) {
                    var nid = el.dataset.nid;
                    var node = self.findMentionNode(tree, nid);
                    if (!node) return;
                    var m = self.nodeMention(node, '');
                    if (m) {
                        el.classList.add('ac-popup-item');
                        self._mentionFiltered.push(el);
                    }
                });
                self.$mentionList.appendChild(wrap);
            }
        });

        if (!anyNode) {
            this.$mentionList.innerHTML = '<div class="ac-popup-empty">无匹配项</div>';
        } else if (q === '') {
            // 新手引导行（2026-11-26 PM 验收）：首屏只有树无指引——用户不知道
            // 「输入可过滤」「点角色后还有一步选派单方式」。仅无搜索词时显示，
            // 一旦用户开始输入（已有过滤心智）即隐去不占地。
            var hint = document.createElement('div');
            hint.className = 'ac-popup-empty';
            hint.style.borderTop = '1px solid var(--ac-border, rgba(127,127,127,.2))';
            hint.style.paddingTop = '6px';
            hint.textContent = '💡 继续输入可过滤 · 点角色/智能体后选派单方式';
            this.$mentionList.appendChild(hint);
        }
        // 默认展开（就近）：项目组展开当前项目（无项目上下文展开首个项目）；
        // 组织组与项目内角色树展开当前角色祖先链——「你的位置」优先可见
        if (q === '' && !this._mentionExpandedInit) {
            this._mentionExpandedInit = true;
            var groups = this._mentionTree || [];
            var pGroup = null, oGroup = null, pNodes = [];
            groups.forEach(function (g) {
                if (g.key === 'project') { pGroup = g; pNodes = g.nodes || []; }
                if (g.key === 'org') { oGroup = g; }
            });
            this._mentionExpanded['grp_project'] = true;
            var curPid = this.projectId || 0;
            var targetPid = curPid > 0 ? curPid : (pNodes.length ? (pNodes[0].id | 0) : 0);
            if (targetPid > 0) this._mentionExpanded['p' + targetPid] = true;
            var curRid = parseInt(this.roleId, 10) || 0;
            if (curRid > 0) {
                if (oGroup) {
                    var op = this.findRolePath(oGroup.nodes, curRid);
                    if (op && op.length) {
                        this._mentionExpanded['grp_org'] = true;
                        op.forEach(function (nid) { self._mentionExpanded[nid] = true; });
                    }
                }
                for (var pi = 0; pi < pNodes.length; pi++) {
                    if ((pNodes[pi].id | 0) !== targetPid) continue;
                    var pp = this.findRolePath(pNodes[pi].roles || [], curRid);
                    if (pp && pp.length) {
                        pp.forEach(function (nid) { self._mentionExpanded[nid] = true; });
                    }
                    break;
                }
            }
            this.renderMentionMenu();
            return;
        }
        this._mentionIndex = 0;
        this.showMentionMenu();
    };

    /* 在组内节点里找 role_id 的根→目标 nid 路径（就近展开用；role 节点经 children/roles 嵌套） */
    AgentChatApp.prototype.findRolePath = function (nodes, roleId) {
        var out = null;
        (function walk(list, trail) {
            if (out || !list) return;
            for (var i = 0; i < list.length; i++) {
                var n = list[i];
                if (!n) continue;
                var nt = trail.concat([n.nid]);
                if (n.kind === 'role' && (n.role_id | 0) === (roleId | 0)) { out = nt; return; }
                var kids = [];
                if (n.children) kids = kids.concat(n.children);
                if (n.roles) kids = kids.concat(n.roles);
                walk(kids, nt);
                if (out) return;
            }
        })(nodes || [], []);
        return out;
    };

    /* 在树中按 nid 查节点（点选时重建 mention 载荷） */
    AgentChatApp.prototype.findMentionNode = function (groups, nid) {
        var found = null;
        function walk(n) {
            if (!n || found) return;
            if (n.nid === nid) { found = n; return; }
            (n.children || []).forEach(walk);
            (n.roles || []).forEach(walk);
            (n.instances || []).forEach(walk);
        }
        groups.forEach(function (g) { (g.nodes || []).forEach(walk); });
        return found;
    };

    AgentChatApp.prototype.onMentionPick = function (e) {
        // 阻止冒泡到 document.onDocClick：点选会重渲染列表（innerHTML=''），
        // 目标节点被摘除后 e.target.closest('.ac-popup') 落空，会误关整个弹层
        // （表现为：点角色/智能体后「派单方式」弹层一闪而过；展开节点也会被关）
        if (e && e.stopPropagation) e.stopPropagation();
        var tog = e.target.closest('[data-act="toggle"], [data-act="group"]');
        if (tog) {
            var nid = tog.dataset.nid;
            var qNow = (this._mentionQuery || '').toLowerCase();
            if (qNow !== '') {
                // 搜索态：展开默认由命中路径决定，用户点箭头=显式覆盖（读当前箭头字形取反）
                var isOpenNow = (tog.textContent || '').trim().charAt(0) === '▾';
                this._mentionSearchToggled = this._mentionSearchToggled || {};
                this._mentionSearchToggled[nid] = !isOpenNow;
            } else {
                this._mentionExpanded[nid] = !this._mentionExpanded[nid];
            }
            this.renderMentionMenu();
            return;
        }
        var modeBtn = e.target.closest('[data-act="mode"]');
        if (modeBtn) {
            var mode = modeBtn.dataset.mode || '';
            var target = this._mentionModeTarget;
            this._mentionStep = 'tree';
            this._mentionModeTarget = null;
            if (mode === '' || !target) {
                this.hideAllPopups();
                this._mentionQuery = null;
                return;
            }
            var mention = this.nodeMention(target.node, mode);
            if (mention) this.insertAtMention(mention);
            return;
        }
        var item = e.target.closest('[data-act="pick"], [data-act="pickrole"], [data-act="pickproject"]');
        if (!item) return;
        var nid = item.dataset.nid;
        var node = this.findMentionNode(this._mentionTree || this.buildMentionTree(), nid);
        if (!node) return;
        // 项目=纯上下文提及：直插不走派单模式二步
        if (node.kind === 'project') {
            var pm = this.nodeMention(node, '');
            if (pm) this.insertAtMention(pm);
            return;
        }
        if (node.kind === 'agent' || node.kind === 'role') {
            // 可派单目标 → 二步选模式
            this._mentionStep = 'mode';
            this._mentionModeTarget = { node: node, label: node.label };
            this.renderMentionMenu();
            this.$input.focus();
            return;
        }
        var m = this.nodeMention(node, '');
        if (m) this.insertAtMention(m);
    };

    AgentChatApp.prototype.execMentionIndex = function (idx) {
        var list = this._mentionFiltered || [];
        const el = list[idx];
        if (!el) return;
        // 复用点击路径（mode/pick/toggle 由 data-act 分流）
        this.onMentionPick({ target: el });
    };

    /* 选中落定：替换 @token + 结构化 mention 入列 + chip 条 */
    AgentChatApp.prototype.insertAtMention = function (mention) {
        const ta = this.$input;
        const pos = ta.selectionStart || 0;
        const before = ta.value.slice(0, this._mentionStart);
        const after = ta.value.slice(pos);
        const insert = '@' + (mention.label || '') + ' ';
        ta.value = before + insert + after;
        const caret = before.length + insert.length;
        // setSelectionRange 兼容性更好（部分内嵌 webview 无 setSelectionStart/End）
        if (typeof ta.setSelectionRange === 'function') {
            ta.setSelectionRange(caret, caret);
        }
        const key = [mention.type, mention.id || '', mention.code || '', mention.role_id || '', mention.delivery || ''].join('|');
        if (!this.pendingMentions.some(function (m) {
            return [m.type, m.id || '', m.code || '', m.role_id || '', m.delivery || ''].join('|') === key;
        })) {
            this.pendingMentions.push(mention);
        }
        this.renderMentionStrip();
        this.hideAllPopups();
        this._mentionQuery = null;
        this._mentionStep = 'tree';
        this._mentionModeTarget = null;
        this._mentionSearchToggled = {};
        this.autosize();
        ta.focus();
    };

    /* pending mentions chip 条（发送前可见/可移除） */
    AgentChatApp.prototype.renderMentionStrip = function () {
        if (!this.$mentionStrip) return;
        const strip = this.$mentionStrip;
        strip.innerHTML = '';
        if (!this.pendingMentions || !this.pendingMentions.length) {
            strip.hidden = true;
            return;
        }
        strip.hidden = false;
        const self = this;
        this.pendingMentions.forEach(function (m, i) {
            const chip = document.createElement('span');
            chip.className = 'ac-mchip';
            const modeZh = { queue: '排队', interrupt: '打断', guide: '引导' }[m.delivery] || '';
            chip.innerHTML = '<span class="ac-mchip-at">@</span>' + escapeHtmlLocal(m.label || '')
                + (modeZh ? '<span class="ac-mchip-mode">' + modeZh + '</span>' : '')
                + '<button type="button" class="ac-mchip-x" data-i="' + i + '" title="移除">×</button>';
            strip.appendChild(chip);
        });
    };

    AgentChatApp.prototype.onMentionStripClick = function (e) {
        const btn = e.target.closest('.ac-mchip-x');
        if (!btn) return;
        const i = parseInt(btn.dataset.i, 10);
        if (i >= 0 && i < this.pendingMentions.length) {
            this.pendingMentions.splice(i, 1);
            this.renderMentionStrip();
        }
    };

    /* ---------- 图片附件 ---------- */

    AgentChatApp.prototype.pickImages = function () {
        if (this.$fileInput) this.$fileInput.click();
    };

    /* 语音输入：浏览器端侧 Web Speech API（zh-CN），识别结果实时填入输入框。
       interimResults 给中间结果，onend/onerror 统一收尾；再点一次停止。 */
    AgentChatApp.prototype.toggleVoiceInput = function () {
        var SR = window.SpeechRecognition || window.webkitSpeechRecognition;
        var btn = this.$micBtn, input = this.$input;
        if (!btn || !input) return;
        // 服务端录音转写进行中/进行SR识别中 → 再点停止
        if (this._mediaRec || this._mediaRecStarting) {
            if (this._mediaRec) { try { this._mediaRec.stop(); } catch (e) {} }
            return;
        }
        if (this._voiceRec) { this._voiceRec.stop(); return; }
        // 已知 SR 不可用或根本不支持 → 直接走服务端转写
        if (!SR || this._sttServerSide) { this._startServerStt(); return; }
        var self = this;
        var launch = function () {
            var rec = new SR();
            self._voiceRec = rec;
            rec.lang = 'zh-CN';
            rec.interimResults = true;
            rec.continuous = false;
            self._voiceBase = input.value;
            self._voiceLastWritten = input.value;
            btn.classList.add('ac-rec');
            rec.onresult = function (e) {
                var txt = '';
                for (var i = e.resultIndex; i < e.results.length; i++) {
                    txt += e.results[i][0].transcript;
                }
                // 录音期间用户手动输入不被覆盖：当前值仍等于上次写入值才用原 base，
                // 否则以当前值为新 base（手动输入优先，识别文本追加其后）
                var cur = input.value;
                var base = (cur === self._voiceLastWritten) ? self._voiceBase : cur;
                var sep = base && !/\s$/.test(base) ? ' ' : '';
                input.value = base + sep + txt;
                self._voiceLastWritten = input.value;
                input.dispatchEvent(new Event('input'));
            };
            var done = function () {
                if (self._voiceRec === rec) self._voiceRec = null;
                btn.classList.remove('ac-rec');
                input.focus();
            };
            rec.onend = done;
            rec.onerror = function (e) {
                var err = e && e.error;
                var msg = null;
                if (err === 'not-allowed') {
                    msg = '麦克风权限被拒绝：点击浏览器地址栏左侧的权限图标，允许麦克风后重试';
                } else if (err === 'network' || err === 'service-not-allowed') {
                    // 浏览器语音识别服务不可达/被禁 → 自动切服务端录音转写
                    self._sttServerSide = true;
                    self.appendMessage('system', '浏览器语音识别不可用（' + (err === 'network' ? '识别服务不可达' : '识别服务被禁用') + '），已切换录音转写模式', { meta: '语音输入' });
                    done();
                    setTimeout(function () { self._startServerStt(); }, 300);
                    return;
                } else if (err === 'audio-capture') {
                    msg = '未检测到麦克风设备，请检查系统音频输入设置';
                } else if (err === 'no-speech') {
                    msg = '没有听到语音内容，请靠近麦克风重试';
                }
                if (msg) self.appendMessage('system', msg, { meta: '语音输入' });
                done();
            };
            try { rec.start(); } catch (err) { done(); }
        };
        // 权限预检：已拒绝直接提示不再空转；待授权先告知用户去弹窗点「允许」
        if (navigator.permissions && navigator.permissions.query) {
            navigator.permissions.query({ name: 'microphone' }).then(function (st) {
                if (st.state === 'denied') {
                    self.appendMessage('system', '麦克风权限被拒绝：点击浏览器地址栏左侧的权限图标，允许麦克风后重试', { meta: '语音输入' });
                    return;
                }
                if (st.state === 'prompt') {
                    self.appendMessage('system', '即将请求麦克风权限：请在浏览器弹出的授权框中点击「允许」', { meta: '语音输入' });
                }
                launch();
            }).catch(launch);
        } else {
            launch();
        }
    };

    /* 服务端录音转写：MediaRecorder 录音 → POST /chat/transcribe → 文本回填输入框。
       触发场景：浏览器不支持 Web Speech API、SR 报 network/service-not-allowed，
       或用户上次已切到本模式（_sttServerSide 记忆，避免每次先空等 SR 失败）。 */
    AgentChatApp.prototype._startServerStt = function () {
        var self = this, btn = this.$micBtn, input = this.$input;
        if (!btn || !input) return;
        if (this._mediaRec || this._mediaRecStarting) return;
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || !window.MediaRecorder) {
            this.appendMessage('system', '当前浏览器不支持录音转写，请使用最新版 Chrome/Edge/Safari', { meta: '语音输入' });
            return;
        }
        this._mediaRecStarting = true;
        navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
            self._mediaRecStarting = false;
            if (self._mediaRec || self._voiceRec) { stream.getTracks().forEach(function (t) { t.stop(); }); return; }
            var mime = '';
            ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4', 'audio/ogg;codecs=opus'].forEach(function (m) {
                if (!mime && MediaRecorder.isTypeSupported(m)) mime = m;
            });
            var rec;
            try {
                rec = mime ? new MediaRecorder(stream, { mimeType: mime }) : new MediaRecorder(stream);
            } catch (e) {
                stream.getTracks().forEach(function (t) { t.stop(); });
                self.appendMessage('system', '录音初始化失败：' + e.message, { meta: '语音输入' });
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
                btn.classList.remove('ac-rec');
                btn.title = '语音输入';
                var type = rec.mimeType || mime || 'audio/webm';
                var blob = new Blob(chunks, { type: type });
                if (!blob.size) {
                    self.appendMessage('system', '未录到音频内容，请重试', { meta: '语音输入' });
                    return;
                }
                self._transcribeBlob(blob, input);
            };
            try {
                rec.start();
            } catch (e) {
                self._mediaRec = null;
                stream.getTracks().forEach(function (t) { t.stop(); });
                self.appendMessage('system', '录音启动失败：' + e.message, { meta: '语音输入' });
                return;
            }
            btn.classList.add('ac-rec');
            btn.title = '录音中，点击停止并转写';
        }).catch(function (err) {
            self._mediaRecStarting = false;
            var denied = err && (err.name === 'NotAllowedError' || err.name === 'SecurityError');
            self.appendMessage('system', denied
                ? '麦克风权限被拒绝：点击浏览器地址栏左侧的权限图标，允许麦克风后重试'
                : '无法访问麦克风：' + ((err && err.message) || '设备不可用'), { meta: '语音输入' });
        });
    };

    /* blob → base64 → POST 转写 → 回填输入框（不自动发送，用户校对后发） */
    AgentChatApp.prototype._transcribeBlob = function (blob, input) {
        var self = this, btn = this.$micBtn;
        btn.classList.add('ac-rec');
        btn.title = '转写中…';
        var reader = new FileReader();
        reader.onload = function () {
            var dataUrl = String(reader.result || '');
            var comma = dataUrl.indexOf(',');
            var b64 = comma >= 0 ? dataUrl.slice(comma + 1) : dataUrl;
            var type = (blob.type || '').toLowerCase();
            var fmt = type.indexOf('mp4') >= 0 || type.indexOf('m4a') >= 0 ? 'mp4'
                : (type.indexOf('ogg') >= 0 ? 'ogg' : 'webm');
            apiPost(self.apiBase + '/transcribe', { audio_base64: b64, format: fmt }).then(function (res) {
                btn.classList.remove('ac-rec');
                btn.title = '语音输入';
                if (res && res.success && res.data && res.data.text) {
                    var txt = String(res.data.text).trim();
                    if (txt) {
                        var cur = (input.value || '').trim();
                        input.value = cur ? cur + ' ' + txt : txt;
                        input.dispatchEvent(new Event('input'));
                        input.focus();
                    } else {
                        self.appendMessage('system', '未识别到语音内容，请重试', { meta: '语音输入' });
                    }
                } else {
                    self.appendMessage('system', '语音转写失败：' + ((res && res.msg) || '未知错误'), { meta: '语音输入' });
                }
            }).catch(function () {
                btn.classList.remove('ac-rec');
                btn.title = '语音输入';
                self.appendMessage('system', '语音转写请求失败，请检查网络后重试', { meta: '语音输入' });
            });
        };
        reader.onerror = function () {
            btn.classList.remove('ac-rec');
            btn.title = '语音输入';
            self.appendMessage('system', '音频读取失败，请重试', { meta: '语音输入' });
        };
        reader.readAsDataURL(blob);
    };

    /* 剪贴板中的图片文件 → 待发队列（非图片内容不拦截，走默认粘贴） */
    AgentChatApp.prototype.onPasteImages = function (e) {
        const cd = e.clipboardData;
        if (!cd || !cd.items) return;
        const files = [];
        for (let i = 0; i < cd.items.length; i++) {
            const it = cd.items[i];
            if (it.kind === 'file') {
                const f = it.getAsFile();
                if (f) files.push(f);
            }
        }
        if (!files.length) return;
        e.preventDefault();
        this.ingestImageFiles(files);
    };

    /* 统一图片入口：附件选择 / 粘贴 / 拖拽共用（image/* 过滤、≤4 张、压缩）。
       BUG-287c：此前非图片与超 4 张静默 return——粘贴板内容已 preventDefault 拦截，
       用户看着内容「消失」零解释。拒绝必须出声。 */
    AgentChatApp.prototype.ingestImageFiles = function (files) {
        const self = this;
        let rejectedType = 0, rejectedCap = 0, accepted = 0;
        Array.prototype.forEach.call(files, function (f) {
            if (!f || !f.type || f.type.indexOf('image/') !== 0) { rejectedType++; return; }
            if (self.pendingImages.length >= 4) { rejectedCap++; return; }
            accepted++;
            const reader = new FileReader();
            reader.onload = function () {
                self.compressImage(reader.result, function (dataUrl) {
                    self.pendingImages.push({ name: f.name || 'image', url: dataUrl });
                    self.renderImageStrip();
                });
            };
            reader.readAsDataURL(f);
        });
        if (rejectedType > 0) {
            notify('仅支持粘贴图片文件（已忽略 ' + rejectedType + ' 个非图片文件）');
        } else if (rejectedCap > 0) {
            notify('最多附加 4 张图片（已忽略 ' + rejectedCap + ' 张）');
        }
    };

    AgentChatApp.prototype.onFilesPicked = function (e) {
        this.ingestImageFiles(e.target.files || []);
        e.target.value = '';
    };

    AgentChatApp.prototype.compressImage = function (dataUrl, done) {
        const img = new Image();
        img.onload = function () {
            const MAX = 1280;
            let w = img.width, h = img.height;
            if (w > MAX || h > MAX) {
                const s = MAX / Math.max(w, h);
                w = Math.round(w * s); h = Math.round(h * s);
            }
            const cv = document.createElement('canvas');
            cv.width = w; cv.height = h;
            cv.getContext('2d').drawImage(img, 0, 0, w, h);
            done(cv.toDataURL('image/jpeg', 0.82));
        };
        img.onerror = function () { done(dataUrl); };
        img.src = dataUrl;
    };

    AgentChatApp.prototype.renderImageStrip = function () {
        this.updateSendState();
        if (!this.$imgStrip) return;
        this.$imgStrip.innerHTML = '';
        this.$imgStrip.hidden = this.pendingImages.length === 0;
        const self = this;
        this.pendingImages.forEach(function (img, i) {
            const chip = el('div', 'ac-img-chip');
            const im = document.createElement('img');
            im.src = img.url; im.alt = img.name;
            chip.appendChild(im);
            const rm = document.createElement('button');
            rm.type = 'button'; rm.textContent = '×'; rm.title = '移除';
            rm.addEventListener('click', function () {
                self.pendingImages.splice(i, 1);
                self.renderImageStrip();
            });
            chip.appendChild(rm);
            self.$imgStrip.appendChild(chip);
        });
    };

    /* 新会话默认值（2026-12-23 用户裁决）：通用角色 + auto-free 免费路由模型。
       项目保持当前选择（无项目时 select 已有「个人会话（无项目）」兜底）。
       auto-free 分组按模型名/code 中的 free 自动识别，不要求手动挑具体模型。 */
    AgentChatApp.prototype.applyNewChatDefaults = function () {
        if (this.$role) {
            var general = (this.roles || []).filter(function (r) {
                return String(r.code || r.role_code || '') === 'general';
            })[0];
            if (general) {
                var gid = general.role_id != null ? general.role_id : general.id;
                this.$role.value = String(gid);
                this.roleId = gid;
                this.roleCode = 'general';
                if (this.rolePicker && this.rolePicker._syncFromSelect) {
                    try { this.rolePicker._syncFromSelect(); } catch (e) {}
                }
            }
        }
        if (this.$model) {
            var list = this.models || [];
            var autoFree = list.filter(function (m) { return String(m.code || '') === 'auto/free'; })[0];
            if (!autoFree) {
                // 同名归并时 auto/free 会被并进 alternatives，从那里找回
                for (var i = 0; i < list.length; i++) {
                    var alts = list[i].alternatives || [];
                    if (alts.indexOf('auto/free') >= 0) { autoFree = { code: 'auto/free', name: 'Free Models Router' }; break; }
                }
            }
            if (!autoFree) {
                autoFree = list.filter(function (m) { return /free/i.test(String(m.code || '') + ' ' + String(m.name || '')); })[0];
            }
            if (autoFree) {
                var code = String(autoFree.code);
                var has = Array.prototype.some.call(this.$model.options, function (o) { return o.value === code; });
                if (!has) {
                    var opt = document.createElement('option');
                    opt.value = code;
                    opt.textContent = '⚡ 自动 · Free 路由';
                    this.$model.appendChild(opt);
                }
                this.$model.value = code;
                this.modelCode = code;
                if (this.modelPicker && this.modelPicker._syncFromSelect) {
                    try { this.modelPicker._syncFromSelect(); } catch (e) {}
                }
            }
        }
    };

    AgentChatApp.prototype.newChat = function () {
        this.sessionId = 0;
        this.sessionTitle = '';
        this.renderSessionOrigin(null);
        this.renderTasksScope();
        this.loadTasksBadge();
        // 深链同步（BUG-05）：新会话清掉 URL 里的旧 session 参数
        try {
            var u3 = new URL(window.location.href);
            u3.searchParams.delete('session');
            window.history.replaceState(null, '', u3.toString());
        } catch (eUrl3) {}
        this._sessionArchived = false;
        this.renderArchivedHint();
        this._stickBottom = true;
        this.stopMessagePoll();
        this._lastMsgId = 0;
        this._pollAppendIds = {};
        this.clearMessages();
        this.$badge.textContent = '';
        this.setTodos([]); // 新会话清空任务清单面板
        this._mentionExpanded = {};
        this._mentionExpandedInit = false;
        this.renderSessionListActive();
        this.$input.focus();
    };

    AgentChatApp.prototype.clearMessages = function () {
        if (this.$col) this.$col.innerHTML = '';
        // 欢迎块复位（BUG-06）：清空消息时恢复展示；首条消息 append 时再次让位
        if (this.$welcome) {
            this.$welcome.style.display = '';
            this.$col.appendChild(this.$welcome);
            // BUG-25：项目语境可能已切换——chips 按当前 projectId 重播种
            this.renderChips();
        }
        // 工具步骤持久表：跨回合/跨块按 tool_call_id 索引，迟到结果可回写已收尾步骤
        // （共享实例会话里系统注入/他任务消息穿插打断「结果紧跟调用」假设的修复）
        this._histSteps = {};
    };

    /* 已归档视图开关：归档会话默认不进列表，需入口可查看/恢复（OPS conv-arch-toggle 对齐） */
    AgentChatApp.prototype.toggleArchivedView = function () {
        this._showArchived = !this._showArchived;
        if (this.$archivedToggle) this.$archivedToggle.classList.toggle('on', this._showArchived);
        if (this.$sessionFilter) this.$sessionFilter.value = '';
        this._sessionFilter = '';
        this.loadSessions();
    };

    AgentChatApp.prototype.loadSessions = function () {
        var self = this;
        // BUG-251：过滤关键词上送服务端全表检索（客户端过滤只对已加载头部生效）
        var q = (this._sessionFilter || '').trim();
        this._sessionOffset = 0;
        apiGet(this.apiBase + '/sessions?channel=all&context_id=' + encodeURIComponent(getContextId()) + '&limit=100'
            + (this._showArchived ? '&status=archived' : '')
            + (q !== '' ? '&q=' + encodeURIComponent(q) : ''))
            .then(function (res) {
                if (!res || !res.success) return;
                const list = (res.data && res.data.sessions) || [];
                self._sessions = list;
                self._hasMore = !!(res.data && res.data.has_more);
                self.renderSessionGroups(list);
                self.renderSessionListActive();
                self.syncSessionBadge();
            }).catch(function () { /* 会话列表加载失败不阻塞聊天 */ });
    };

    /* 会话状态点静默刷新：拉取与 loadSessions 同口径列表，合并动态字段回
       _sessions，并原地更新已渲染的 .ac-session-dot（class+tooltip）——
       不重建列表 DOM，行内重命名/操作菜单/滚动位置不受影响。
       用途：本会话发送后切走、或其他标签页/实例发起的回合，其「在工作」
       色点能在 ~20s 内反映真实状态，而不是等回合结束才 loadSessions。 */
    AgentChatApp.prototype.refreshSessionDots = function () {
        var self = this;
        if (this._dotRefreshInflight) return;
        // 行内重命名进行中跳过（保守：虽不重建 DOM，避免状态字段合并时序干扰）
        if (this.$sessionList && this.$sessionList.querySelector('.ac-session-rename')) return;
        this._dotRefreshInflight = true;
        apiGet(this.apiBase + '/sessions?channel=all&context_id=' + encodeURIComponent(getContextId()) + '&limit=100' + (this._showArchived ? '&status=archived' : ''))
            .then(function (res) {
                self._dotRefreshInflight = false;
                if (!res || !res.success) return;
                var list = (res.data && res.data.sessions) || [];
                var byId = {};
                list.forEach(function (s) { byId[parseInt(s.session_id, 10)] = s; });
                (self._sessions || []).forEach(function (s) {
                    var fresh = byId[parseInt(s.session_id, 10)];
                    if (!fresh) return;
                    ['dot', 'activity_status', 'activity_at', 'confirmed_at', 'updated_at', 'message_count', 'unread_reports'].forEach(function (k) {
                        if (fresh[k] !== undefined) s[k] = fresh[k];
                    });
                });
                var DOT_TIP = { running: '在工作', error: '异常', done: '工作完成（待确认）', confirmed: '已确认' };
                self.$sessionList.querySelectorAll('.ac-session[data-session-id]').forEach(function (node) {
                    var s = byId[parseInt(node.dataset.sessionId, 10) || 0];
                    if (!s) return;
                    var dot = node.querySelector('.ac-session-dot');
                    if (dot) {
                        var st = s.dot || '';
                        var nextCls = 'ac-session-dot' + (st ? ' ' + st : '');
                        if (dot.className !== nextCls) dot.className = nextCls;
                        var tip = DOT_TIP[st] || '';
                        if (dot.title !== tip) dot.title = tip;
                    }
                    // 未读汇报角标原地更新
                    var ucnt = parseInt(s.unread_reports, 10) || 0;
                    var ub = node.querySelector('.ac-session-unread');
                    if (ucnt > 0) {
                        var utext = ucnt > 99 ? '99+' : String(ucnt);
                        if (!ub) {
                            ub = el('span', 'ac-session-unread');
                            var anchor = node.querySelector('.ac-session-ops');
                            if (anchor) { node.insertBefore(ub, anchor); } else { node.appendChild(ub); }
                        }
                        if (ub.textContent !== utext) ub.textContent = utext;
                        var utip = '未读汇报 ' + ucnt + ' 条';
                        if (ub.title !== utip) ub.title = utip;
                    } else if (ub) {
                        ub.remove();
                    }
                });
            })
            .catch(function () { self._dotRefreshInflight = false; });
    };

    /* ---------- 会话列表：项目 → 角色 两级分组 + 状态色点 ---------- */

    /* 回合可见性：发送后用户切换到其他会话时，流式 DOM 写入全部抑制
       （回复仍正常落库，回本会话经历史加载可见）；生命周期事件不受影响 */
    AgentChatApp.prototype._turnVisible = function () {
        var bound = this._turnSid || this._turnOriginSid;
        var cur = parseInt(this.sessionId, 10) || 0;
        // 回合会话未解析（新会话首个事件前）：仅新会话态视图可见
        if (!bound) return !cur;
        return cur === bound;
    };

    /* 回合会话归属：仅当用户仍停留在回合会话视图（或新会话态未跳走）时接管 sessionId，
       避免 agent_info/completed 事件把用户正查看的会话抢回 */
    AgentChatApp.prototype._adoptTurnSession = function (sid) {
        sid = parseInt(sid, 10) || 0;
        if (sid > 0 && !this._turnSid) this._turnSid = sid;
        var bound = this._turnSid || sid;
        var cur = parseInt(this.sessionId, 10) || 0;
        var origin = parseInt(this._turnOriginSid, 10) || 0;
        var stillOnTurn = (!cur && !origin)
            || cur === origin
            || cur === bound;
        if (stillOnTurn && bound) {
            this.sessionId = bound;
            this.renderTasksScope();
            // 深链同步（BUG-05）：新会话首个回合建出 session 后 URL 即刻可分享/刷新不丢
            try {
                var u2 = new URL(window.location.href);
                u2.searchParams.set('session', String(bound));
                window.history.replaceState(null, '', u2.toString());
            } catch (eUrl2) {}
            this.syncSessionBadge();
        }
        if (bound) this.rememberActiveTaskSession(bound);
    };

    /* 顶栏徽标：会话标题 · #ID（标题截断靠 CSS 省略号，tooltip 显示全量） */
    AgentChatApp.prototype.syncSessionBadge = function (session) {
        if (!this.$badge) return;
        var sess = session || null;
        if (!sess && this.sessionId) {
            sess = (this._sessions || []).find(function (x) {
                return parseInt(x.session_id, 10) === parseInt(this.sessionId, 10);
            }.bind(this));
        }
        if (!sess) {
            if (this.sessionId) {
                this.$badge.textContent = '#' + this.sessionId;
                this.$badge.title = t('clickCopySessionId', '点击复制会话 ID');
            } else {
                this.$badge.textContent = t('unsavedSession', '未保存会话');
                this.$badge.title = t('unsavedSessionHint', '发送第一条消息后自动保存');
            }
            return;
        }
        var title = String(sess.title || '').trim();
        var id = '#' + (sess.session_id || sess.id || this.sessionId || '');
        this.$badge.textContent = title ? (title + ' · ' + id) : id;
        this.$badge.title = (title ? title + '\n' : '') + t('clickCopySessionId', '点击复制会话 ID') + ' ' + id;
    };

    /**
     * BUG-357/358 同族：agent_code（落账常带 role_ 前缀）翻牌中文名。
     * 角色目录已加载时优先 name；查无此 role 退回裸码（但剥掉 role_ 前缀，
     * 机器码前缀对用户是零信息量噪音）。meta 行与会话列表实例名共用。
     */
    AgentChatApp.prototype.agentDisplayOf = function (agentCode) {
        const disp0 = String(agentCode || '').trim();
        if (!disp0) return '';
        const bare = disp0.replace(/^role_/, '');
        const hit = (this.allRoles || this.roles || []).find(function (x) {
            return x.code === disp0 || x.role_code === disp0
                || x.code === bare || x.role_code === bare
                || ('role_' + (x.code || '')) === disp0 || ('role_' + (x.role_code || '')) === disp0;
        });
        if (hit && hit.name) return hit.name;
        return bare;
    };

    AgentChatApp.prototype.roleNameOf = function (roleId) {
        // 名称查询走全量角色：会话列表跨项目分组，私有角色名也要显示
        const r = (this.allRoles || this.roles || []).find(function (x) {
            return parseInt(x.role_id || x.id, 10) === roleId;
        });
        return r ? (r.name || r.code || ('#' + roleId)) : (roleId > 0 ? ('角色#' + roleId) : '未绑定角色');
    };

    AgentChatApp.prototype.projectNameOf = function (projectId) {
        if (!projectId) return '通用会话';
        const p = (this.projects || []).find(function (x) { return parseInt(x.id, 10) === projectId; });
        return p ? p.name : ('项目#' + projectId);
    };

    /* 角色在组织树中的深度（parent_role_id 链；越小越靠上）——组内排序用 */
    AgentChatApp.prototype.roleDepthOf = function (roleId) {
        const roles = this.allRoles || this.roles || [];
        const parentOf = {};
        roles.forEach(function (x) {
            const id = parseInt(x.role_id || x.id, 10);
            if (id > 0) parentOf[id] = parseInt(x.parent_role_id, 10) || 0;
        });
        let depth = 0, cur = roleId, guard = 0;
        while (parentOf[cur] > 0 && guard++ < 16) {
            cur = parentOf[cur];
            depth++;
        }
        return depth;
    };

    AgentChatApp.prototype.onSessionFilterInput = function () {
        this._sessionFilter = (this.$sessionFilter.value || '').trim().toLowerCase();
        if (this._sessions) this.renderSessionGroups(this._sessions);
        // BUG-251：关键词过滤服务端化——客户端过滤只对已加载 100 条生效（96% 会话
        // 不可见不可检索）。debounce 400ms 触发服务端 q 检索（SQL concat_like 全表），
        // 结果替换 _sessions；清空关键词时回退普通列表。
        var self = this;
        if (this._sessionFilterTimer) clearTimeout(this._sessionFilterTimer);
        this._sessionFilterTimer = setTimeout(function () {
            self._sessionOffset = 0;
            self.loadSessions();
        }, 400);
    };

    /* 会话列表加载更多：服务端分页窗口递进（BUG-251） */
    AgentChatApp.prototype.loadMoreSessions = function () {
        if (this._loadingMore) return;
        this._loadingMore = true;
        var self = this;
        this._sessionOffset = (this._sessionOffset || 0) + 100;
        var base = this.apiBase + '/sessions?channel=all&context_id=' + encodeURIComponent(getContextId()) + '&limit=100'
            + (this._showArchived ? '&status=archived' : '')
            + '&offset=' + this._sessionOffset
            + (this._sessionFilter ? '&q=' + encodeURIComponent(this._sessionFilter) : '');
        apiGet(base).then(function (res) {
            self._loadingMore = false;
            if (!res || !res.success) return;
            var list = (res.data && res.data.sessions) || [];
            var seen = {};
            (self._sessions || []).forEach(function (s) { seen[parseInt(s.session_id, 10)] = 1; });
            var fresh = list.filter(function (s) { return !seen[parseInt(s.session_id, 10)]; });
            self._sessions = (self._sessions || []).concat(fresh);
            self._hasMore = !!(res.data && res.data.has_more);
            self.renderSessionGroups(self._sessions);
            self.renderSessionListActive();
        }).catch(function () { self._loadingMore = false; });
    };

    AgentChatApp.prototype.renderSessionGroups = function (list) {
        const self = this;
        this.$sessionList.innerHTML = '';
        // 会话筛选：命中标题/实例编码/角色名/项目名/会话ID，命中时全组展开不截断
        const kw = (this._sessionFilter || '');
        const filtering = kw.length > 0;
        // 状态图例筛选（BUG-07）：dot 状态精确过滤，与文本筛选可叠加
        if (this._dotFilter) {
            var dotWanted = this._dotFilter;
            list = list.filter(function (s) { return (s.dot || '') === dotWanted; });
        }
        if (filtering) {
            list = list.filter(function (s) {
                const hay = [
                    s.title || '', s.agent_code || '', String(s.session_id || ''),
                    self.roleNameOf(parseInt(s.role_id, 10) || 0),
                    self.projectNameOf(parseInt(s.project_id, 10) || 0),
                ].join(' ').toLowerCase();
                return hay.indexOf(kw) >= 0;
            });
        }
        if (!list.length) {
            // BUG-241（2026-12-01 R133）：归档视图空态失语修复——原实现非筛选空态恒渲染
            // 裸「—」，点开「已归档」若当前上下文无归档会话，用户看到一片空白无解释，
            // 无法分辨「真空无归档」「加载失败」「开关没生效」三种截然不同的情形。
            // 三种空态各自直给语义+行动指引；普通视图保持极简（活跃列表为空是高频正常态）。
            // BUG-262（2026-12-02 R151）：状态图例筛选不计入 filtering 判定——点「异常」
            // 图例过滤为空时渲染「暂无会话 点击新会话开始」，语义全拧：用户明明在排查异常，
            // 空态恰恰意味着「无异常=好消息」却被文案误导成「功能没数据」。dot 筛选独立成支。
            const DOT_EMPTY = { running: '在工作', error: '异常', done: '待确认', confirmed: '已确认' };
            const emptyText = filtering
                ? '— 无匹配会话 —'
                : (this._dotFilter
                    ? '— 无' + (DOT_EMPTY[this._dotFilter] || '该状态') + '会话 — 再次点击图例可取消筛选'
                    : (this._showArchived
                        ? '— 暂无已归档会话 — 归档的会话会出现在这里，发送消息可自动恢复'
                        : '— 暂无会话 — 点击上方「新会话」开始'));
            // BUG-241②：空态行专用类——.ac-session 基类 white-space:nowrap+ellipsis 是为
            // 会话标题单行截断设计的，多字引导文案直接流出侧栏边界被裁断（1440 截图实证）。
            this.$sessionList.appendChild(el('div', 'ac-session ac-session-empty', emptyText));
            return;
        }
        const DOT_TIP = { running: '在工作', error: '异常', done: '工作完成（待确认）', confirmed: '已确认' };
        const CAP = 10; // 每个角色组默认显示条数

        // project_id → role_id → items
        const projectMap = {};
        const projectOrder = [];
        list.forEach(function (s) {
            const pid = parseInt(s.project_id, 10) || 0;
            const rid = parseInt(s.role_id, 10) || 0;
            if (!projectMap[pid]) {
                projectMap[pid] = { roles: {}, order: [] };
                projectOrder.push(pid);
            }
            const pg = projectMap[pid];
            if (!pg.roles[rid]) {
                pg.roles[rid] = [];
                pg.order.push(rid);
            }
            pg.roles[rid].push(s);
        });
        // 项目组排序：有项目的按 id 升序在前，通用(0) 在后；组内角色按树深→id
        projectOrder.sort(function (a, b) {
            const ra = a > 0 ? a : 999999, rb = b > 0 ? b : 999999;
            return ra - rb;
        });

        const expanded = this._groupExpanded || (this._groupExpanded = {});
        const caret = function (open) { return open ? '▾' : '▸'; };

        // 同名单会话消歧：实例会话常同名（实例·role_xxx），追加 #sid 区分
        const labelCount = {};
        list.forEach(function (s) {
            const lb = (s.title && String(s.title).trim())
                || (s.is_instance ? ('实例·' + (self.agentDisplayOf(s.agent_code || '') || self.roleNameOf(parseInt(s.role_id, 10) || 0))) : ('#' + s.session_id));
            labelCount[lb] = (labelCount[lb] || 0) + 1;
        });
        const dupLabels = {};
        Object.keys(labelCount).forEach(function (k) { if (labelCount[k] > 1) dupLabels[k] = 1; });

        projectOrder.forEach(function (pid) {
            const pg = projectMap[pid];
            pg.order.sort(function (a, b) {
                const da = self.roleDepthOf(a), db = self.roleDepthOf(b);
                return da !== db ? da - db : a - b;
            });
            const total = pg.order.reduce(function (n, rid) { return n + pg.roles[rid].length; }, 0);
            const pKey = 'p' + pid;
            const pOpen = filtering || expanded[pKey] !== false;

            const pGroup = el('div', 'ac-sgroup');
            const pHead = el('div', 'ac-sgroup-head');
            pHead.appendChild(el('span', 'ac-caret', caret(pOpen)));
            pHead.appendChild(el('span', null, (pid > 0 ? '📁 ' : '💬 ') + self.projectNameOf(pid)));
            const pCount = el('span', 'ac-group-count', String(total));
            pCount.title = total + ' 个会话';
            pHead.appendChild(pCount);
            pHead.dataset.groupKey = pKey;
            const pBody = el('div', 'ac-sgroup-body' + (pOpen ? '' : ' collapsed'));

            pg.order.forEach(function (rid) {
                const items = pg.roles[rid];
                const rKey = pKey + '|' + rid;
                const rOpen = filtering || expanded[rKey] !== false;
                const rGroup = el('div', 'ac-rgroup');
                const rHead = el('div', 'ac-rgroup-head');
                rHead.appendChild(el('span', 'ac-caret', caret(rOpen)));
                rHead.appendChild(el('span', null, '◆ ' + self.roleNameOf(rid)));
                const rCount = el('span', 'ac-group-count', String(items.length));
                rCount.title = items.length + ' 个会话';
                rHead.appendChild(rCount);
                rHead.dataset.groupKey = rKey;
                const rBody = el('div', 'ac-rgroup-body' + (rOpen ? '' : ' collapsed'));

                const showAll = filtering || !!expanded[rKey + ':all'];
                const visible = showAll ? items : items.slice(0, CAP);
                visible.forEach(function (s) {
                    rBody.appendChild(self.buildSessionItem(s, DOT_TIP, dupLabels));
                });
                if (!showAll && items.length > CAP) {
                    const more = el('div', 'ac-session-more', '还有 ' + (items.length - CAP) + ' 条会话，点击展开');
                    more.dataset.groupKey = rKey + ':all';
                    rBody.appendChild(more);
                }
                rGroup.appendChild(rHead);
                rGroup.appendChild(rBody);
                pBody.appendChild(rGroup);
            });

            pGroup.appendChild(pHead);
            pGroup.appendChild(pBody);
            self.$sessionList.appendChild(pGroup);
        });

        // BUG-251：加载更多页脚——has_more 时给深挖入口（服务端分页 offset 递进），
        // 2600+ 会话池里越过头部 100 条的历史会话可达；检索态同理（q 命中稀疏于全表）。
        if (this._hasMore) {
            const moreBtn = el('button', 'ac-loadmore', this._loadingMore ? '加载中…' : '加载更多会话');
            moreBtn.type = 'button';
            moreBtn.id = 'acSessionLoadMore';
            if (this._loadingMore) moreBtn.disabled = true;
            moreBtn.addEventListener('click', function (ev) {
                ev.stopPropagation();
                self.loadMoreSessions();
            });
            this.$sessionList.appendChild(moreBtn);
        }
    };

    AgentChatApp.prototype.buildSessionItem = function (s, dotTips, dupLabels) {
        const sid = parseInt(s.session_id, 10) || 0;
        const item = el('div', 'ac-session');
        item.dataset.sessionId = sid;
        const dotState = s.dot || '';
        const dot = el('span', 'ac-session-dot' + (dotState ? ' ' + dotState : ''));
        dot.title = dotTips[dotState] || '';
        item.appendChild(dot);
        let label = (s.title && String(s.title).trim())
            || (s.is_instance ? ('实例·' + (this.agentDisplayOf(s.agent_code || '') || this.roleNameOf(parseInt(s.role_id, 10) || 0))) : ('#' + sid));
        const titleEl = el('span', 'ac-session-title', label);
        titleEl.title = label;
        item.appendChild(titleEl);
        // 同名单消歧：#sid 作为独立徽标不参与截断，保证可区分
        if (dupLabels && dupLabels[label] && !/·#\d+$/.test(label)) {
            const sidB = el('span', 'ac-session-sid', '#' + sid);
            sidB.title = '会话ID ' + sid;
            item.appendChild(sidB);
        }
        if (s.is_instance) {
            const badge = el('span', 'ac-session-inst', '实例');
            badge.title = '智能体实例会话（数字员工工作上下文）';
            item.appendChild(badge);
        }
        const isArchived = s.status === 'archived';
        if (isArchived) {
            item.classList.add('archived');
            const ab = el('span', 'ac-session-arch', '归档');
            ab.title = '已归档会话（发送消息将自动恢复）';
            item.appendChild(ab);
        }
        const unread = parseInt(s.unread_reports, 10) || 0;
        if (unread > 0) {
            const ub = el('span', 'ac-session-unread', unread > 99 ? '99+' : String(unread));
            ub.title = '未读汇报 ' + unread + ' 条';
            item.appendChild(ub);
        }
        const opsBtn = el('button', 'ac-session-ops', '⋯');
        opsBtn.type = 'button';
        opsBtn.title = '会话操作';
        opsBtn.dataset.sessionId = sid;
        item.appendChild(opsBtn);
        return item;
    };

    /* 组头点击：折叠/展开（事件委托，头部不是 .ac-session 不会误触打开） */
    AgentChatApp.prototype.onGroupHeadClick = function (e) {
        const head = e.target.closest('.ac-sgroup-head, .ac-rgroup-head, .ac-session-more');
        if (!head || !head.dataset.groupKey) return;
        const key = head.dataset.groupKey;
        this._groupExpanded = this._groupExpanded || {};
        if (key.slice(-4) === ':all') {
            this._groupExpanded[key] = !this._groupExpanded[key];
        } else {
            // 组默认展开：false→true；undefined/true→false
            this._groupExpanded[key] = this._groupExpanded[key] === false;
        }
        if (this._sessions) this.renderSessionGroups(this._sessions);
        this.renderSessionListActive();
    };

    AgentChatApp.prototype.renderSessionListActive = function () {
        const items = this.$sessionList.querySelectorAll('.ac-session[data-session-id]');
        items.forEach(function (node) {
            node.classList.toggle('active', String(node.dataset.sessionId) === String(this.sessionId));
        }.bind(this));
    };

    AgentChatApp.prototype.onSessionClick = function (e) {
        if (e.target.closest('.ac-session-ops')) return; // 操作按钮不触发打开
        if (e.target.closest('.ac-session-rename')) return; // 重命名输入不触发打开
        const el = e.target.closest('.ac-session[data-session-id]');
        if (!el) return;
        const sid = parseInt(el.dataset.sessionId, 10) || 0;
        if (!sid || sid === this.sessionId) return;
        this.openSession(sid);
    };

    /* ---------- 会话项操作菜单 ---------- */

    AgentChatApp.prototype.onSessionOpsClick = function (e) {
        const btn = e.target.closest('.ac-session-ops');
        if (!btn) return;
        e.stopPropagation();
        const sid = parseInt(btn.dataset.sessionId, 10) || 0;
        if (!sid) return;
        this.hideAllPopups();
        this.showSessionOpsMenu(btn, sid);
    };

    AgentChatApp.prototype.showSessionOpsMenu = function (anchor, sid) {
        const self = this;
        let menu = document.getElementById('agentSessionOpsMenu');
        if (!menu) {
            menu = el('div', 'ac-popup');
            menu.id = 'agentSessionOpsMenu';
            document.body.appendChild(menu);
        }
        menu.innerHTML = '';
        const sess = (this._sessions || []).find(function (x) { return parseInt(x.session_id, 10) === sid; });
        const isArchived = !!(sess && sess.status === 'archived');
        const ops = [
            { op: 'export', label: '导出 Markdown', icon: '⤓' },
            { op: 'rename', label: '重命名', icon: '✎' },
            { op: 'fork', label: '分叉会话', icon: '⑂' },
            { op: 'rewind', label: '回退最后一轮', icon: '⏪' },
            { op: 'compact', label: '压缩历史', icon: '🗜' },
            isArchived
                ? { op: 'unarchive', label: '取消归档', icon: '↩' }
                : { op: 'archive', label: '归档会话', icon: '🗄' },
            { op: 'delete', label: '删除会话', icon: '✕' },
        ];
        // 破坏性操作二次确认（与节点删除同一口径）；delete 走带资产选择的专用弹层
        const NEEDS_CONFIRM = {
            rewind: '将删除该会话的最后一轮对话（消息不可恢复），继续？',
            archive: '归档后会话将从列表中隐藏（可在「已归档」视图恢复），继续？',
            // 压缩改写历史原文不可恢复——与 rewind 同级确认（slash /compact 早有此确认，菜单漏了）
            compact: '将把该会话历史压缩为摘要，原始消息不可恢复，继续？',
        };
        ops.forEach(function (o) {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'ac-popup-item' + (o.op === 'delete' ? ' ac-popup-danger' : '');
            b.innerHTML = '<span class="ac-popup-icon">' + o.icon + '</span>' + escapeHtmlLocal(o.label);
            b.addEventListener('click', function () {
                menu.hidden = true;
                if (o.op === 'rename') { self.startSessionRename(sid); return; }
                if (o.op === 'delete') { self.askSessionDeleteAssets(sid); return; }
                const warn = NEEDS_CONFIRM[o.op];
                // BUG-42：原生 confirm 阻塞线程/样式穿越——统一 agentConfirm 非阻塞弹层
                if (warn) {
                    window.agentConfirm(warn, function () { self.execSessionOp(sid, o.op); });
                    return;
                }
                self.execSessionOp(sid, o.op);
            });
            menu.appendChild(b);
        });
        menu.hidden = false;
        const ar = anchor.getBoundingClientRect();
        menu.style.position = 'fixed';
        menu.style.left = Math.max(8, ar.right - 200) + 'px';
        menu.style.top = (ar.bottom + 4) + 'px';
        menu.style.bottom = 'auto';
    };

    /* 删除会话的资产选择弹层：保留（默认，产物打来源快照便于后续在产物台账管理）
       或级联删除关联产物。选择后走 execSessionOp 提交 with_assets */
    AgentChatApp.prototype.askSessionDeleteAssets = function (sid) {
        const self = this;
        const old = document.getElementById('ac-del-assets-pop');
        if (old) old.remove();
        const pop = document.createElement('div');
        pop.id = 'ac-del-assets-pop';
        pop.className = 'ac-popup';
        pop.style.cssText = 'position:fixed;z-index:120;left:50%;top:30%;transform:translateX(-50%);width:340px;padding:14px;';
        pop.innerHTML =
            '<div style="font-size:14px;font-weight:600;margin-bottom:8px">删除会话</div>' +
            '<div style="font-size:12.5px;color:var(--ac-text-2);margin-bottom:10px">会话将删除（不再出现在列表）。该会话产生的关联产物如何处理？</div>' +
            '<label style="display:flex;align-items:flex-start;gap:8px;font-size:12.5px;cursor:pointer;margin-bottom:6px">' +
            '<input type="checkbox" id="ac-del-assets-cb" style="margin-top:2px">' +
            '<span>同时删除关联产物（不可恢复）<br><span style="color:var(--ac-text-3);font-size:11.5px">不勾选=保留产物，并在产物台账标记来源便于以后管理</span></span>' +
            '</label>' +
            '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px">' +
            '<button type="button" id="ac-del-assets-cancel" style="padding:5px 14px;border-radius:7px;border:1px solid var(--ac-border);background:transparent;color:var(--ac-text);cursor:pointer;font-size:12.5px">取消</button>' +
            '<button type="button" id="ac-del-assets-ok" style="padding:5px 14px;border-radius:7px;border:none;background:#c0564a;color:#fff;cursor:pointer;font-size:12.5px">删除会话</button>' +
            '</div>';
        document.body.appendChild(pop);
        const close = function () { pop.remove(); };
        pop.querySelector('#ac-del-assets-cancel').addEventListener('click', close);
        pop.querySelector('#ac-del-assets-ok').addEventListener('click', function () {
            const withAssets = !!(pop.querySelector('#ac-del-assets-cb') || {}).checked;
            close();
            self.execSessionOp(sid, 'delete', { with_assets: withAssets ? 1 : 0 });
        });
    };

    AgentChatApp.prototype.execSessionOp = function (sid, op, extraBody) {
        const self = this;
        const paths = {
            export: { method: 'GET', path: this.apiBase + '/export?session_id=' + sid },
            fork: { method: 'POST', path: this.apiBase + '/fork', body: { session_id: sid } },
            rewind: { method: 'POST', path: this.apiBase + '/rewind', body: { session_id: sid } },
            compact: { method: 'POST', path: this.apiBase + '/compact', body: { session_id: sid } },
            archive: { method: 'POST', path: this.apiBase + '/archive', body: { session_id: sid } },
            unarchive: { method: 'POST', path: this.apiBase + '/unarchive', body: { session_id: sid } },
            delete: { method: 'POST', path: this.apiBase + '/delete', body: { session_id: sid } },
        };
        const spec = paths[op];
        if (!spec) return;
        if (extraBody && spec.body) {
            for (const k in extraBody) {
                if (Object.prototype.hasOwnProperty.call(extraBody, k)) spec.body[k] = extraBody[k];
            }
        }
        const req = spec.method === 'GET' ? apiGet(spec.path) : apiPost(spec.path, spec.body);
        req.then(function (res) {
            if (!res || !res.success) {
                notify((res && res.msg) || '操作失败');
                return;
            }
            if (op === 'export' && res.data && res.data.markdown) {
                const blob = new Blob([res.data.markdown], { type: 'text/markdown;charset=utf-8' });
                const a = document.createElement('a');
                a.href = URL.createObjectURL(blob);
                a.download = 'session-' + sid + '.md';
                a.click();
                URL.revokeObjectURL(a.href);
                return;
            }
            if (op === 'fork' && res.data && res.data.session_id) {
                // BUG-247：分叉成功必须反馈+直达——此前只静默刷列表，
                // 用户在 17+ 会话的列表里根本找不到刚分叉出来的新会话
                const newSid = parseInt(res.data.session_id, 10) || 0;
                notify('已分叉为新会话 #' + newSid, 'success');
                self.loadSessions();
                if (newSid > 0) {
                    // 与 slash /fork 同口径：分叉意图=在新分支上继续，直接切入
                    setTimeout(function () { self.openSession(newSid); }, 350);
                }
                return;
            }
            if (op === 'rewind') {
                // 服务端的 msg 是人话结果（「已回退，删除 N 条消息」）——展示给用户
                notify(res.msg || '已回退', 'success');
            }
            if (op === 'compact') {
                if (res.skipped) {
                    notify(res.msg || '历史较短，无需压缩', 'info');
                } else {
                    const est = (res.data && res.data.est_tokens) ? ('，压缩后约 ' + res.data.est_tokens + ' tokens') : '';
                    notify((res.msg || '已压缩') + est, 'success');
                }
            }
            if (op === 'archive' || op === 'unarchive' || op === 'rename' || op === 'delete') {
                if (res.msg) notify(res.msg, 'success');
            }
            if (sid === self.sessionId && (op === 'rewind' || op === 'compact')) {
                self.openSession(sid);
            }
            if (op === 'unarchive' && sid === self.sessionId) {
                self._sessionArchived = false;
                self.renderArchivedHint();
            }
            if (op === 'archive' && sid === self.sessionId) {
                // BUG-242 姊妹病灶：归档「当前打开中」的会话——onSessionClick 对同 sid
                // 早退（不再 openSession），_sessionArchived 若不同步，发送侧
                // 自动恢复分支不触发、提示条不渲染，用户失明写消息进幽灵会话。
                self._sessionArchived = true;
                self.renderArchivedHint();
            }
            if (op === 'delete' && sid === self.sessionId) {
                // 删的是当前打开的会话：回到新会话态，避免继续向已删会话发消息
                self.newChat();
            }
            self.loadSessions();
        }).catch(function () {
            notify('操作失败，请稍后重试');
        });
    };

    /* 会话重命名（OPS conv-rename 对齐）：列表项标题原位换成输入框，
       Enter/失焦提交，Esc 取消；成功后刷新列表与当前会话标题 */
    AgentChatApp.prototype.startSessionRename = function (sid) {
        const item = this.$sessionList
            ? this.$sessionList.querySelector('.ac-session[data-session-id="' + sid + '"]')
            : document.querySelector('.ac-session[data-session-id="' + sid + '"]');
        const titleEl = item ? item.querySelector('.ac-session-title') : null;
        if (!titleEl || titleEl.tagName === 'INPUT') return;
        const self = this;
        const sess = (this._sessions || []).find(function (x) { return parseInt(x.session_id, 10) === sid; });
        const cur = sess && sess.title ? String(sess.title) : '';
        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'ac-session-rename';
        input.value = cur;
        input.maxLength = 200;
        titleEl.replaceWith(input);
        input.focus();
        input.select();
        let done = false;
        const finish = function (commit) {
            if (done) return;
            done = true;
            const v = (input.value || '').trim();
            if (!commit || !v || v === cur) {
                self.loadSessions();
                return;
            }
            apiPost(self.apiBase + '/rename', { session_id: sid, title: v }).then(function (res) {
                if (!res || !res.success) {
                    notify((res && res.msg) || '重命名失败');
                }
                if (sess) sess.title = v;
                self.loadSessions();
            }).catch(function () { notify('重命名失败，请稍后重试'); self.loadSessions(); });
        };
        input.addEventListener('blur', function () { finish(true); });
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); finish(true); }
            if (e.key === 'Escape') { e.preventDefault(); finish(false); }
        });
    };

    /* 会话来源条：上游流程/节点创建的会话 → 「返回流程并高亮」。
       origin 由 history API 的 data.origin 下发（{flow_id, flow_name, node_key}）。 */
    AgentChatApp.prototype.renderSessionOrigin = function (origin) {
        var bar = this.root.querySelector('#agentSessionOrigin');
        var text = this.root.querySelector('#agentSessionOriginText');
        if (!bar || !text) return;
        if (!origin || !origin.flow_id) {
            this._origin = null;
            bar.hidden = true;
            return;
        }
        this._origin = origin;
        var label = '由流程「' + (origin.flow_name || ('#' + origin.flow_id)) + '」创建';
        if (origin.node_key) label += ' · 节点 ' + origin.node_key;
        text.textContent = label;
        text.title = label;
        bar.hidden = false;
    };

    /* ---------- 执行模式：服务器 / 脱壳（常驻顶栏右侧） ----------
       server = 回合由服务端 AgentEngine 执行（默认，行为不变）
       detached = 回合由客户机 worker 执行，服务端只记录与控制（/detached <消息>） */
    AgentChatApp.prototype.initExecMode = function () {
        var self = this;
        this.execMode = 'detached';
        try {
            this.execMode = localStorage.getItem('ac.execMode') === 'server' ? 'server' : 'detached';
        } catch (e) {}
        this.$execMode = this.root.querySelector('#agentExecMode');
        if (!this.$execMode) return;
        this.renderExecMode();
        this.$execMode.addEventListener('click', function () {
            self.execMode = self.execMode === 'detached' ? 'server' : 'detached';
            try { localStorage.setItem('ac.execMode', self.execMode); } catch (e) {}
            self.renderExecMode();
            notify(self.execMode === 'detached'
                ? '已切到脱壳模式：/detached <消息> 由客户端 worker 执行'
                : '已切回服务器模式', 'success');
        });
    };

    AgentChatApp.prototype.renderExecMode = function () {
        if (!this.$execMode) return;
        var detached = this.execMode === 'detached';
        this.$execMode.textContent = detached ? '⚡ 脱壳模式' : '☁ 服务器模式';
        this.$execMode.dataset.mode = detached ? 'detached' : 'server';
        this.$execMode.title = detached
            ? '脱壳模式：回合在客户机 worker 执行，服务端只记录与控制（/detached <消息>）'
            : '服务器模式：回合由服务端智能体执行（点击切换）';
    };

    /* 脱壳回合（客户端 Web Worker 执行）：真线程跑 验签 → 握手 → 模型 → 检查点 → 收口；
       主线程只渲染与落账。服务端只记录与控制。 */
    AgentChatApp.prototype.runDetachedTurn = async function (text) {
        var self = this;
        var sid = parseInt(this.sessionId, 10) || 0;
        if (!sid) { this.appendMessage('assistant', '（当前无会话，请先发送一条消息建立会话）'); return; }
        if (!text) { this.appendMessage('assistant', '用法：/detached <消息>'); return; }
        var modelCode = (this.$model && this.$model.value) || this.modelCode || '';
        var history = [];
        try {
            var res = await apiGet(this.apiBase + '/history?session_id=' + sid + '&limit=20');
            var msgs = (res && res.data && res.data.messages) || [];
            history = msgs.filter(function (m) { return m.role === 'user' || m.role === 'assistant'; })
                .slice(-16)
                .map(function (m) { return { role: m.role, content: String(m.content || '').slice(0, 4000) }; });
        } catch (e) {}
        await apiPost(this.apiBase + '/append', { session_id: sid, role: 'user', content: text });
        // 工具广告面：脱壳 worker 与角色同源的工具表（否则 worker 无工具、不是智能体）
        var detachedTools = [];
        try {
            var ctxRes = await apiGet(this.apiBase + '/session-context?session_id=' + sid);
            detachedTools = (ctxRes && ctxRes.data && Array.isArray(ctxRes.data.tools)) ? ctxRes.data.tools : [];
        } catch (e) {}
        // 可感知标识：明确写出「在哪执行」，用户不用猜
        this.appendMessage('system', '⚡ 脱壳模式：本回合在客户端 Web Worker 线程执行（服务端只记录与控制）');
        var worker;
        try {
            worker = new Worker('/Weline/Agent/view/statics/js/detached-thread.js?v=' + Date.now(), { type: 'module' });
        } catch (e) {
            this.appendMessage('assistant', '脱壳 worker 启动失败（浏览器不支持 module worker）：' + ((e && e.message) || e));
            return;
        }
        worker.onmessage = function (ev) {
            var m = ev.data || {};
            if (m.type === 'step') {
                self.appendMessage('system', '· 脱壳 worker：' + m.step);
                return;
            }
            if (m.type === 'error') {
                self.appendMessage('assistant', '脱壳回合失败：' + (m.error || 'unknown'));
                worker.terminate();
                return;
            }
            if (m.type === 'done') {
                apiPost(self.apiBase + '/append', { session_id: sid, role: 'assistant', content: m.reply || '' })
                    .then(function () { return self.openSession(sid, { preserveModel: true }); })
                    .then(function () { notify('脱壳回合完成（客户端 worker 执行）', 'success'); })
                    .catch(function () {});
                worker.terminate();
            }
        };
        worker.onerror = function (ev) {
            self.appendMessage('assistant', '脱壳 worker 错误：' + ((ev && ev.message) || 'unknown'));
            try { worker.terminate(); } catch (e) {}
        };
        worker.postMessage({ baseUrl: window.location.origin, projectId: this.projectId || 0, sessionId: sid, modelCode: modelCode, text: text, history: history, tools: detachedTools });
    };

    AgentChatApp.prototype.openSession = function (sessionId, opts) {
        var self = this;
        var preserveModel = !!(opts && opts.preserveModel);
        // 并发点击防护：只认最后一次点击的响应，避免慢响应把界面切回旧会话
        this._openSeq = (this._openSeq || 0) + 1;
        var openSeq = this._openSeq;
        return apiGet(this.apiBase + '/history?session_id=' + sessionId + '&limit=100')
            .catch(function (e) {
                // 静默失败会让用户以为「点了没反应」：接口异常必须可见
                if (openSeq === self._openSeq && window.agentToast) {
                    window.agentToast('会话打开失败：' + (e && e.message ? e.message : e), 'error');
                }
                return null;
            })
            .then(function (res) {
                if (openSeq !== self._openSeq) return;
                if (!res || !res.success) {
                    if (window.agentToast) {
                        window.agentToast('会话打开失败：' + ((res && res.msg) || '服务无响应'), 'error');
                    }
                    return;
                }
                self.sessionId = sessionId;
                self.renderTasksScope();
                self.loadTasksBadge();
                // 深链同步（BUG-05）：URL 跟随当前会话——刷新/复制链接/分享
                // 均不丢上下文。replaceState 不污染浏览器历史栈。
                try {
                    var u = new URL(window.location.href);
                    u.searchParams.set('session', String(sessionId));
                    window.history.replaceState(null, '', u.toString());
                } catch (eUrl) {}
                // 汇报已读：打开会话即清未读角标（服务端记 last_report_read_at）
                apiPost(self.apiBase + '/report-read', { session_id: sessionId }).catch(function () {});
                var ubNode = self.$sessionList
                    ? self.$sessionList.querySelector('.ac-session[data-session-id="' + sessionId + '"] .ac-session-unread')
                    : null;
                if (ubNode) ubNode.remove();
                (self._sessions || []).forEach(function (s) {
                    if (parseInt(s.session_id, 10) === parseInt(sessionId, 10)) s.unread_reports = 0;
                });
                self._sessionArchived = !!(res.data && res.data.session && res.data.session.status === 'archived');
                self.renderArchivedHint();
                // 产物面板开着时切会话 → 本会话口径即时刷新
                if (self.$dlvPanel && !self.$dlvPanel.hidden && !self._dlvScopeAll) self.loadDlv();
                self.clearMessages();
                const session = res.data && res.data.session;
                self.syncSessionBadge(session);
                // 上游创建者（流程/节点）→ 来源条「返回流程并高亮」
                self.renderSessionOrigin(res.data && res.data.origin);
                // 产物角标随会话切换刷新（本会话口径）
                self.loadDlvBadge();
                // 任务清单：会话 metadata.todos 持久化恢复（重开会话面板不丢）
                var metaTodos = [];
                try {
                    var rawMeta = session ? session.metadata : null;
                    var meta = typeof rawMeta === 'string' ? JSON.parse(rawMeta) : rawMeta;
                    if (meta && Array.isArray(meta.todos)) metaTodos = meta.todos;
                } catch (e) {}
                self.setTodos(metaTodos);
                // 同步会话绑定的项目，保证 @派单与项目边界校验一致
                const sidProjectId = session ? parseInt(session.project_id, 10) || 0 : 0;
                if (self.$project && self.projectId !== sidProjectId) {
                    self.projectId = sidProjectId;
                    self.$project.value = String(sidProjectId);
                    // 可见的下拉按钮文案由树选择器维护：只改原生 select 会让按钮停在旧项目
                    if (self.projectPicker && self.projectPicker.setValue) self.projectPicker.setValue(String(sidProjectId));
                    // 项目切换 → 角色目录重过滤（silent：下方角色同步块负责回写）
                    self.applyRoleFilter({ silent: true });
                }
                // 会话-角色绑定：角色下拉回同步到会话 role_id（不改绑当前会话）
                const sidRoleId = session ? parseInt(session.role_id, 10) || 0 : 0;
                if (sidRoleId > 0 && String(self.$role.value) !== String(sidRoleId)) {
                    const hasOpt = Array.prototype.some.call(self.$role.options, function (o) {
                        return parseInt(o.value, 10) === sidRoleId;
                    });
                    if (hasOpt) {
                        self.$role.value = String(sidRoleId);
                        // 可见的角色按钮文案同步（否则顶栏显示上一个角色，与会话内容错位）
                        if (self.rolePicker && self.rolePicker.setValue) self.rolePicker.setValue(String(sidRoleId));
                        const rr = (self.roles || []).find(function (x) {
                            return parseInt(x.role_id || x.id, 10) === sidRoleId;
                        });
                        self.roleId = sidRoleId;
                        self.roleCode = rr ? (rr.code || rr.role_code || '') : '';
                        self.renderWelcomeRole();
                    }
                }
                // 会话项目/角色上下文变化 → @菜单「就近」展开重算
                self._mentionExpanded = {};
                self._mentionExpandedInit = false;
                const messages = (res.data && res.data.messages) || [];
                self._lastMsgId = 0;
                self._pollAppendIds = {};
                messages.forEach(function (m) {
                    const mr = String(m.role || '');
                    const role = mr === 'user' ? 'user' : (mr === 'system' ? 'system' : 'assistant');
                    // 工具调用历史重建（REQ-031 验收修复）：assistant.tool_calls → 步骤卡，
                    // tool 结果行 → 结算到对应步骤；不再把 tool 行渲染成裸 JSON 气泡。
                    // 回合边界：遇到非工具消息即收尾当前块（未匹配结果标「未返回结果」）。
                    // BUG-342a（2026-12-03）：tool_calls 先提取延后渲染——生成序是
                    // 「正文先说→工具后调」（两者同 iteration 产出），原实现步卡先行
                    // 把序倒置成「先调后说」，阅读因果链断裂（sess2728 用户实证投诉）。
                    let deferredTcs = null;
                    if (mr === 'assistant' && m.tool_calls) {
                        let tcs = null;
                        try { tcs = typeof m.tool_calls === 'string' ? JSON.parse(m.tool_calls) : m.tool_calls; } catch (eTc) { tcs = null; }
                        if (Array.isArray(tcs) && tcs.length) {
                            deferredTcs = tcs;
                        }
                    }
                    if (mr === 'tool') {
                        const resText = String(m.content || '');
                        let resOk = true;
                        try {
                            const ro = JSON.parse(resText);
                            if (ro && (ro.error || ro.success === false)) resOk = false;
                        } catch (eRo) {}
                        self.resolveToolStep({
                            tool_call_id: m.tool_call_id || '',
                            skill_code: m.tool_name || 'tool',
                            success: resOk,
                            result: resOk ? resText : undefined,
                            error: resOk ? undefined : resText
                        });
                        return;
                    }
                    if (self.activeTools) self.finalizeToolsBlock();
                    // BUG-61：真空 assistant 行（无正文且无 tool_calls 载体）跳过渲染——
                    // 空白泡没有任何信息量，只会让用户以为「消息没加载出来」。
                    // 历史遗留行（BUG-61 前中断/失败遗迹）从此不再糊脸；新回合的
                    // 失败/中断有 ⚠ 错误说明行（finish=error/aborted）正常渲染。
                    if (mr === 'assistant' && !String(m.content || '').trim()) {
                        const midSkip = parseInt(m.message_id || 0, 10) || 0;
                        if (midSkip > self._lastMsgId) self._lastMsgId = midSkip;
                        if (midSkip > 0) self._pollAppendIds[midSkip] = true;
                        // BUG-342a 同族：纯工具载体行跳过正文气泡后，延后工具步仍须落位
                        if (deferredTcs) {
                            deferredTcs.forEach(function (tc) {
                                if (!tc || !tc.function) return;
                                self.appendToolStep({
                                    tool_call_id: tc.id || '',
                                    skill_code: tc.function.name || 'tool',
                                    arguments: tc.function.arguments || ''
                                });
                            });
                        }
                        return;
                    }
                    // meta_json.images：历史消息里的图片附件（发送时随 meta 持久化）；
                    // meta_json.finish=max_steps：单回合工具上限标记 → 「继续」入口
                    let msgImages = null, finishMaxSteps = false, msgMeta = null;
                    if (m.meta_json) {
                        try {
                            msgMeta = typeof m.meta_json === 'string' ? JSON.parse(m.meta_json) : m.meta_json;
                        } catch (e) { msgMeta = null; }
                    }
                    // 选择问题卡：meta.kind=choice_question 的 system 消息渲染为交互卡片而非文本气泡
                    if (msgMeta && msgMeta.kind === 'choice_question') {
                        const mid0 = parseInt(m.message_id || 0, 10) || 0;
                        if (mid0 > self._lastMsgId) self._lastMsgId = mid0;
                        if (mid0 > 0) self._pollAppendIds[mid0] = true;
                        self.appendChoiceCard(msgMeta, { messageId: mid0 });
                        return;
                    }
                    // 巡检汇报卡：历史重放只渲染不通知（报告不是待办，重播打扰无意义）
                    if (msgMeta && msgMeta.kind === 'team_report') {
                        const midRp = parseInt(m.message_id || 0, 10) || 0;
                        if (midRp > self._lastMsgId) self._lastMsgId = midRp;
                        if (midRp > 0) self._pollAppendIds[midRp] = true;
                        self.appendTeamReportCard(msgMeta, { messageId: midRp, content: m.content || '' });
                        return;
                    }
                    // 转述触发指令（dispatch-relay-identity）：内部唤醒消息，不进气泡流
                    if (role === 'user' && msgMeta && msgMeta.kind === 'dispatch_relay') {
                        const midRl = parseInt(m.message_id || 0, 10) || 0;
                        if (midRl > self._lastMsgId) self._lastMsgId = midRl;
                        if (midRl > 0) self._pollAppendIds[midRl] = true;
                        return;
                    }
                    if (role === 'user' && msgMeta && Array.isArray(msgMeta.images) && msgMeta.images.length) {
                        msgImages = msgMeta.images;
                    }
                    if (role === 'assistant' && msgMeta && msgMeta.finish === 'max_steps') {
                        finishMaxSteps = true;
                    }
                    const mid = parseInt(m.message_id || 0, 10) || 0;
                    if (mid > self._lastMsgId) self._lastMsgId = mid;
                    if (mid > 0) self._pollAppendIds[mid] = true;
                    const ts = parseInt(m.created_at || 0, 10) || 0;
                    const metaParts = [];
                    var agentDisp = self.agentDisplayOf(m.agent_code || '');
                    // 模型码 likewise：grok/grok-4.7 供应商前缀路径对用户无意义，取尾段
                    var modelDisp = m.model_code || '';
                    if (modelDisp && modelDisp.indexOf('/') !== -1) {
                        modelDisp = modelDisp.split('/').pop();
                    }
                    const who = agentDisp || modelDisp ? [agentDisp, modelDisp].filter(Boolean).join(' / ') : '';
                    if (who) metaParts.push(who);
                    if (ts > 0) {
                        const d = new Date(ts * 1000);
                        const today = new Date();
                        const sameDay = d.toDateString() === today.toDateString();
                        metaParts.push(sameDay
                            ? ('今天 ' + String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0'))
                            : (String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0') + ' ' + String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0')));
                    }
                    // 本回合 token 用量（服务端聚合估算写入 input/output_tokens 列）
                    const inTok = parseInt(m.input_tokens || 0, 10) || 0;
                    const outTok = parseInt(m.output_tokens || 0, 10) || 0;
                    if (role === 'assistant' && (inTok + outTok) > 0) {
                        metaParts.push('↑' + self._fmtTok(inTok) + ' ↓' + self._fmtTok(outTok));
                    }
                    if (role === 'system') {
                        metaParts.unshift(String(m.content || '').indexOf('【团队派单结果】') === 0 ? '协作回流' : '系统');
                    }
                    self.appendMessage(role, m.content || '', {
                        meta: metaParts.join(' · '),
                        images: msgImages,
                        messageId: mid,
                        finishMaxSteps: finishMaxSteps,
                    });
                    // BUG-342a：正文气泡落位后再渲染本 iteration 的工具步——
                    // 恢复「先说后调」的真实生成序（步卡出现在正文下方而非上方）
                    if (deferredTcs) {
                        deferredTcs.forEach(function (tc) {
                            if (!tc || !tc.function) return;
                            self.appendToolStep({
                                tool_call_id: tc.id || '',
                                skill_code: tc.function.name || 'tool',
                                arguments: tc.function.arguments || ''
                            });
                        });
                    }
                });
                // 历史末尾仍开着的工具块收尾（回合中断在工具阶段的场景）
                if (self.activeTools) self.finalizeToolsBlock();
                // 待审批工具调用补回：审批请求到达时若回合不可见（切走会话/刷新），
                // SSE 卡片被抑制但引擎仍在等——历史接口下发 pending 列表，这里补渲染，
                // 否则审批只能等 120s 超时静默失败。req_id 去重防与实时 SSE 卡片重复。
                var pendingAps = (res.data && res.data.pending_approvals) || [];
                pendingAps.forEach(function (pa) {
                    if (!pa || !pa.req_id) return;
                    if (self.$col.querySelector('.ac-approval[data-req-id="' + pa.req_id + '"]')) return;
                    self.appendApprovalCard(pa);
                });
                self.renderSessionListActive();
                self.loadSessionConfig(sessionId, preserveModel);
                self.scrollBottom(true);
                self.startMessagePoll();
                // 点开即确认（含角色后代级联）：刷新列表让色点反映最新确认态
                self.loadSessions();
            }).catch(function () {});
    };

    /* ---------- 会话级配置（work_mode / exec_tier / kb_ids） ---------- */

    AgentChatApp.prototype.loadSessionConfig = function (sessionId, preserveModel) {
        var self = this;
        apiGet(this.apiBase + '/session-config?session_id=' + sessionId).then(function (res) {
            if (!res || !res.success || !res.data) return;
            const cfg = res.data;
            self.workMode = cfg.work_mode || '';
            self.execTier = ['ask', 'plan', 'code'].indexOf(cfg.exec_tier) >= 0 ? cfg.exec_tier : 'code';
            self.kbIds = Array.isArray(cfg.kb_ids) ? cfg.kb_ids.map(Number) : [];
            self.paintKbButton();
            if (cfg.sandbox_managed) {
                self.sandboxManaged = cfg.sandbox_managed;
                self.sandboxOn = cfg.sandbox !== false;
                self.sandboxRoot = cfg.sandbox_root || '';
            }
            // 会话持久化模型 → 恢复下拉（preserveModel=切换流程中不回读，防竞态）
            if (!preserveModel && cfg.model_code && self.$model) {
                var has = Array.prototype.some.call(self.$model.options, function (o) { return o.value === cfg.model_code; });
                if (has) {
                    self.modelCode = cfg.model_code;
                    self.$model.value = cfg.model_code;
                    if (self.modelPicker && self.modelPicker._syncFromSelect) self.modelPicker._syncFromSelect();
                }
            }
            self.syncTierChips();
            self.syncWorkModeLabel();
            self.syncSandboxChip();
        }).catch(function () {});
    };

    AgentChatApp.prototype.syncTierChips = function () {
        if (!this.$tierGroup) return;
        const tier = this.execTier;
        this.$tierGroup.querySelectorAll('.ac-tier-chip').forEach(function (b) {
            b.classList.toggle('on', b.dataset.tier === tier);
        });
    };

    /* ---------- 工作模式 ---------- */

    AgentChatApp.prototype.loadWorkModes = function () {
        var self = this;
        apiGet(this.apiBase + '/workmodes?project_id=' + (this.projectId || 0)).then(function (res) {
            if (!res || !res.success) return;
            self.workModes = (res.data && res.data.work_modes) || [];
            self.renderWorkModeMenu();
            self.syncWorkModeLabel();
        }).catch(function () {});
    };

    AgentChatApp.prototype.syncWorkModeLabel = function () {
        if (!this.$workModeLabel) return;
        if (!this.workMode) {
            // 显示解析链结果：自动·模式名，明示「跟随默认」状态
            const m = this.workModes.find(function (w) { return w.builtin && w.code === 'science'; }) || this.workModes[0];
            this.$workModeLabel.textContent = m ? ('自动·' + m.name) : '模式';
            return;
        }
        const modeIdOf = function (w) { return w.work_mode_id || w.id || w.code; };
        const m = this.workModes.find(function (w) { return String(modeIdOf(w)) === String(this.workMode); }.bind(this))
            || this.workModes.find(function (w) { return w.code === this.workMode; }.bind(this));
        this.$workModeLabel.textContent = m ? m.name : this.workMode;
    };

    AgentChatApp.prototype.renderWorkModeMenu = function () {
        if (!this.$workModeList) return;
        this.$workModeList.innerHTML = '';
        const auto = document.createElement('button');
        auto.type = 'button';
        auto.className = 'ac-popup-item' + (this.workMode === '' ? ' sel' : '');
        auto.dataset.mode = '';
        auto.innerHTML = '<span class="ac-popup-icon">⚙</span>跟随默认（自动解析）<span class="ac-popup-sub">自动</span>';
        this.$workModeList.appendChild(auto);
        this.workModes.forEach(function (w) {
            const b = document.createElement('button');
            b.type = 'button';
            const modeId = w.work_mode_id || w.id || w.code;
            b.className = 'ac-popup-item' + (String(modeId) === String(this.workMode) ? ' sel' : '');
            b.dataset.mode = modeId;
            b.innerHTML = '<span class="ac-popup-icon">◆</span>' + escapeHtmlLocal(w.name || w.code)
                + '<span class="ac-popup-sub">' + escapeHtmlLocal(w.builtin ? '内置' : '项目') + '</span>';
            // 悬浮显示该模式的方法论说明（prompt 首行摘要）
            const desc = String(w.prompt || '').split('\n').map(function (l) { return l.trim(); })
                .filter(Boolean).slice(0, 2).join(' ');
            if (desc) b.title = desc.length > 160 ? desc.slice(0, 160) + '…' : desc;
            this.$workModeList.appendChild(b);
        }.bind(this));
    };

    function escapeHtmlLocal(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    AgentChatApp.prototype.toggleWorkModeMenu = function (e) {
        if (e && e.stopPropagation) e.stopPropagation();
        const wasHidden = !this.$workModeMenu || this.$workModeMenu.hidden;
        this.hideAllPopups();
        if (this.$workModeMenu && wasHidden) {
            this.renderWorkModeMenu();
            this.positionPopup(this.$workModeMenu, this.$workModeChip);
            this.$workModeMenu.hidden = false;
        }
    };

    AgentChatApp.prototype.onWorkModePick = function (e) {
        const item = e.target.closest('.ac-popup-item');
        if (!item) return;
        this.workMode = item.dataset.mode || '';
        this.syncWorkModeLabel();
        this.renderWorkModeMenu();
        this.$workModeMenu.hidden = true;
        if (this.sessionId) this.persistSessionConfig({ work_mode: this.workMode });
    };

    /* ---------- 执行档位 ---------- */

    AgentChatApp.prototype.onTierPick = function (e) {
        const b = e.target.closest('.ac-tier-chip');
        if (!b) return;
        this.execTier = b.dataset.tier || 'code';
        this.syncTierChips();
        if (this.sessionId) this.persistSessionConfig({ exec_tier: this.execTier });
    };

    /* ---------- KB 绑定 ---------- */

    AgentChatApp.prototype.toggleKbMenu = function (e) {
        if (e && e.stopPropagation) e.stopPropagation();
        const wasHidden = !this.$kbMenu || this.$kbMenu.hidden;
        this.hideAllPopups();
        if (this.$kbMenu && wasHidden) {
            this.positionPopup(this.$kbMenu, this.$kbBtn);
            this.renderKbMenu();
            this.$kbMenu.hidden = false;
        }
    };

    AgentChatApp.prototype.renderKbMenu = function () {
        if (!this.$kbList) return;
        this.$kbList.innerHTML = '';
        const projects = (this.projects || []).filter(function (p) { return p.id > 0; });
        if (!projects.length) {
            this.$kbList.innerHTML = '<div class="ac-popup-empty">暂无可绑定的项目知识库</div>';
            return;
        }
        const self = this;
        projects.forEach(function (p) {
            const label = document.createElement('label');
            label.className = 'ac-kb-item';
            const cb = document.createElement('input');
            cb.type = 'checkbox';
            cb.checked = self.kbIds.indexOf(Number(p.id)) >= 0;
            cb.dataset.kbId = p.id;
            label.appendChild(cb);
            const nameSpan = document.createElement('span');
            nameSpan.className = 'ac-kb-name';
            nameSpan.textContent = p.name || ('#' + p.id);
            nameSpan.title = p.name || ('#' + p.id);
            label.appendChild(nameSpan);
            const sub = document.createElement('span');
            sub.className = 'ac-popup-sub';
            sub.textContent = '项目知识库 #' + p.id;
            label.appendChild(sub);
            this.$kbList.appendChild(label);
        }.bind(this));
    };

    AgentChatApp.prototype.saveKbBinding = function () {
        const ids = [];
        if (this.$kbList) {
            this.$kbList.querySelectorAll('input[data-kb-id]:checked').forEach(function (cb) {
                ids.push(Number(cb.dataset.kbId));
            });
        }
        this.kbIds = ids;
        this.$kbMenu.hidden = true;
        if (this.sessionId) this.persistSessionConfig({ kb_ids: ids });
        // BUG-41：保存零反馈——toast 回执 + 按钮可视态
        notify(ids.length ? '知识库绑定已保存（' + ids.length + ' 个项目）' : '知识库绑定已清空', 'success');
        this.paintKbButton();
    };

    AgentChatApp.prototype.clearKbBinding = function () {
        this.kbIds = [];
        this.renderKbMenu();
        if (this.sessionId) this.persistSessionConfig({ kb_ids: [] });
        notify('知识库绑定已清空', 'success');
        this.paintKbButton();
    };

    /* BUG-41：KB 按钮可视态——有绑定时点亮，title 明示数量 */
    AgentChatApp.prototype.paintKbButton = function () {
        if (!this.$kbBtn) return;
        const n = (this.kbIds || []).length;
        this.$kbBtn.classList.toggle('on', n > 0);
        this.$kbBtn.title = n > 0 ? ('知识库绑定：' + n + ' 个项目') : '知识库绑定';
    };

    /* ---------- 会话配置持久化 ---------- */

    AgentChatApp.prototype.persistSessionConfig = function (patch) {
        if (!this.sessionId) return;
        const body = { session_id: this.sessionId };
        Object.keys(patch).forEach(function (k) { body[k] = patch[k]; });
        apiPost(this.apiBase + '/session-config', body).catch(function () {});
    };

    /* ---------- 项目沙盒 ---------- */

    AgentChatApp.prototype.decorateProjectOptions = function () {
        if (!this.$project) return;
        const self = this;
        this.$project.querySelectorAll('option').forEach(function (opt) {
            const pid = parseInt(opt.value, 10) || 0;
            if (pid <= 0) { opt.title = ''; return; }
            const p = (self.projects || []).find(function (x) { return x.id === pid; });
            if (!p) return;
            const parts = [];
            if (p.workdir) parts.push(p.workdir);
            if (p.sandbox === 0) parts.push('sandbox: off');
            opt.title = parts.join(' · ');
            if (p.sandbox === 0 && opt.textContent.indexOf('🔓') < 0) {
                opt.textContent += ' 🔓';
            }
        });
    };

    /** 展示态：已开会话用会话配置；待建新会话按所选项目推断 */
    /* ---------- 项目仓库 / 沙盒 / GitLab 设置 ---------- */

    AgentChatApp.prototype.openProjectModal = function () {
        if (!this.$projectModal) return;
        this.$projectModal.hidden = false;
        this.loadProjectSettings();
    };

    AgentChatApp.prototype.closeProjectModal = function () {
        if (this.$projectModal) this.$projectModal.hidden = true;
    };

    AgentChatApp.prototype.loadProjectSettings = function () {
        var self = this;
        if (!this.$projectBody) return;
        var pid = parseInt(this.projectId, 10) || 0;
        var title = this.root.querySelector('#agentProjectModalTitle');
        if (pid <= 0) {
            if (title) title.textContent = '项目详情';
            this.$projectBody.innerHTML = '<div class="ac-proj-msg">当前是个人会话（无项目）。<a href="/agent/frontend/team#projects" target="_blank" rel="noopener">去项目管理</a> 选择或新建项目。</div>';
            return;
        }
        this.$projectBody.innerHTML = '<div style="padding:12px;color:var(--ac-text-3);font-size:12px">加载中…</div>';
        apiGet(this.projectApiBase + '/projects').then(function (res) {
            if (!res || !res.success) {
                self.$projectBody.innerHTML = '<div class="ac-proj-msg err">' + escapeHtmlLocal((res && res.msg) || '加载失败') + '</div>';
                return;
            }
            var list = (res.data && res.data.list) || [];
            var p = list.filter(function (x) { return parseInt(x.project_id, 10) === pid; })[0];
            self.$projectBody.innerHTML = '';
            if (!p) {
                if (title) title.textContent = '项目详情';
                self.$projectBody.innerHTML = '<div class="ac-proj-msg">项目 #' + pid + ' 不存在或已删除。<a href="/agent/frontend/team#projects" target="_blank" rel="noopener">去项目管理</a></div>';
                return;
            }
            if (title) title.textContent = '项目详情 · ' + (p.name || ('#' + p.project_id));
            self.$projectBody.appendChild(self.renderProjectCard(p));
        });
    };

    AgentChatApp.prototype.field = function (label, input) {
        var f = document.createElement('div');
        f.className = 'ac-field';
        var l = document.createElement('label');
        l.textContent = label;
        f.appendChild(l);
        f.appendChild(input);
        return f;
    };

    AgentChatApp.prototype.renderProjectCard = function (p) {
        var self = this;
        var card = document.createElement('div');
        card.className = 'ac-proj-card';
        var h = document.createElement('h4');
        h.appendChild(document.createTextNode('#' + p.project_id + ' '));
        var nameInput = document.createElement('input');
        nameInput.type = 'text'; nameInput.value = p.name || '';
        nameInput.style.cssText = 'flex:1;padding:4px 8px;border-radius:6px;border:1px solid var(--ac-border);background:var(--ac-bg);color:var(--ac-text);font-size:12px';
        h.appendChild(nameInput);
        card.appendChild(h);

        var grid = document.createElement('div');
        grid.className = 'ac-proj-grid';
        function inp(val, ph) {
            var i = document.createElement('input');
            i.type = 'text'; i.value = val || ''; i.placeholder = ph || '';
            return i;
        }
        var workdir = inp(p.workdir, '/path/to/project（沙盒工作区）');
        var repoUrl = inp(p.repo_url, 'repo 地址（gitlab 开通后自动填）');
        var gh = inp((p.remotes && p.remotes.github && p.remotes.github.url) || '', 'https://github.com/org/repo.git');
        var gitee = inp((p.remotes && p.remotes.gitee && p.remotes.gitee.url) || '', 'https://gitee.com/org/repo.git');
        var mode = document.createElement('select');
        [['local', '本地仓库'], ['gitlab', 'GitLab'], ['mirror', '镜像']].forEach(function (pair) {
            var o = document.createElement('option');
            o.value = pair[0]; o.textContent = pair[1];
            if ((p.repo_mode || 'local') === pair[0]) o.selected = true;
            mode.appendChild(o);
        });
        var sandboxLabel = document.createElement('label');
        sandboxLabel.style.cssText = 'display:flex;align-items:center;gap:6px;font-size:12px;color:var(--ac-text-2)';
        var sandboxCb = document.createElement('input');
        sandboxCb.type = 'checkbox'; sandboxCb.checked = p.sandbox !== 0;
        sandboxLabel.appendChild(sandboxCb);
        sandboxLabel.appendChild(document.createTextNode('沙盒（文件/命令限制在 workdir）'));
        grid.appendChild(self.field('项目名称', nameInput));
        grid.appendChild(self.field('工作目录', workdir));
        grid.appendChild(self.field('仓库模式', mode));
        grid.appendChild(self.field('仓库地址', repoUrl));
        grid.appendChild(self.field('GitHub 远程', gh));
        grid.appendChild(self.field('Gitee 远程', gitee));
        card.appendChild(grid);
        card.appendChild(sandboxLabel);
        if (p.repo_path) {
            var rp = document.createElement('div');
            rp.style.cssText = 'font-size:11px;color:var(--ac-text-3);margin-top:6px';
            rp.textContent = 'GitLab: ' + p.repo_path;
            card.appendChild(rp);
        }

        var ops = document.createElement('div');
        ops.className = 'ac-proj-ops';
        var msg = document.createElement('div');
        msg.className = 'ac-proj-msg';
        function say(text, ok) { msg.textContent = text; msg.className = 'ac-proj-msg ' + (ok ? 'ok' : 'err'); }
        function btn(text, fn) {
            var b = document.createElement('button');
            b.type = 'button'; b.textContent = text;
            b.addEventListener('click', function () { fn(b); });
            ops.appendChild(b);
            return b;
        }
        btn('保存', function (b) {
            b.disabled = true;
            apiPost(self.projectApiBase + '/save', {
                project_id: p.project_id,
                name: nameInput.value.trim() || p.name,
                workdir: workdir.value.trim(),
                sandbox: sandboxCb.checked ? 1 : 0,
                repo_mode: mode.value,
                repo_url: repoUrl.value.trim(),
                remotes: {
                    github: { url: gh.value.trim() },
                    gitee: { url: gitee.value.trim() },
                },
            }).then(function (res) {
                b.disabled = false;
                say(res && res.success ? '已保存' : ((res && res.msg) || '保存失败'), !!(res && res.success));
                if (res && res.success) self.loadProjectSettings();
            });
        });
        btn('本地 Git', function (b) {
            b.disabled = true;
            apiPost(self.projectApiBase + '/repo-provision', { project_id: p.project_id, provider: 'local' })
                .then(function (res) {
                    b.disabled = false;
                    say((res && res.msg) || (res && res.success ? '完成' : '失败'), !!(res && res.success));
                    if (res && res.success) self.loadProjectSettings();
                });
        });
        btn('开通 GitLab', function (b) {
            b.disabled = true;
            apiPost(self.projectApiBase + '/repo-provision', { project_id: p.project_id, provider: 'gitlab' })
                .then(function (res) {
                    b.disabled = false;
                    say((res && res.msg) || (res && res.success ? '完成' : '失败'), !!(res && res.success));
                    if (res && res.success) self.loadProjectSettings();
                });
        });
        card.appendChild(ops);
        card.appendChild(msg);
        return card;
    };

    AgentChatApp.prototype.refreshProjects = function () {
        var self = this;
        apiGet(this.projectApiBase + '/projects').then(function (res) {
            if (!res || !res.success) return;
            var items = [{ id: 0, name: '个人会话（无项目）', workdir: '', sandbox: 1 }];
            ((res.data && res.data.list) || []).forEach(function (p) {
                items.push({
                    id: p.project_id,
                    name: (p.name || '') + ' (#' + p.project_id + ')',
                    workdir: p.workdir || '',
                    sandbox: p.sandbox === 0 ? 0 : 1,
                });
            });
            self.projects = items;
            if (self.$project) {
                var cur = self.projectId;
                self.fillSelect(self.$project, self.projects, 'name', 'id', 'projectId');
                self.$project.value = String(cur);
                self.projectId = parseInt(self.$project.value, 10) || 0;
                if (self.projectPicker) self.projectPicker.refresh({ nodes: self.buildProjectNodes() });
            }
        });
    };

    AgentChatApp.prototype.sandboxDisplayState = function () {
        if (this.sessionId) {
            return { on: this.sandboxOn !== false, managed: this.sandboxManaged || 'session', root: this.sandboxRoot || '' };
        }
        if (this.projectId > 0) {
            const p = (this.projects || []).find(function (x) { return x.id === this.projectId; }.bind(this));
            return {
                on: p ? p.sandbox !== 0 : true,
                managed: 'project',
                root: p ? (p.workdir || '') : '',
            };
        }
        return { on: this.sandboxOn !== false, managed: 'session', root: this.sandboxRoot || '' };
    };

    AgentChatApp.prototype.syncSandboxChip = function () {
        if (!this.$sandboxChip) return;
        const st = this.sandboxDisplayState();
        this.$sandboxChip.classList.toggle('on', st.on);
        this.$sandboxChip.classList.toggle('locked', st.managed === 'project');
        const titles = {
            project_on: '沙盒由项目配置管理：文件与命令限制在项目工作目录 ' + (st.root || '') + ' 内',
            project_off: '项目已关闭沙盒（管理员配置）',
            session_on: '沙盒已开启：文件与命令限制在工作目录 ' + (st.root || '框架根') + ' 内，点击关闭',
            session_off: '沙盒已关闭：文件与命令不受目录限制，点击重新开启',
        };
        const key = (st.managed === 'project' ? 'project_' : 'session_') + (st.on ? 'on' : 'off');
        this.$sandboxChip.title = titles[key] || '';
    };

    AgentChatApp.prototype.onSandboxToggle = function () {
        const st = this.sandboxDisplayState();
        if (st.managed === 'project') return; // 项目会话锁定：沙盒跟随项目配置
        const self = this;
        const next = !st.on;
        if (!this.sessionId) {
            // 新会话未创建：先记为预设，首条消息随 turn 下发
            this.sandboxOn = next;
            this.syncSandboxChip();
            return;
        }
        apiPost(this.apiBase + '/session-config', { session_id: this.sessionId, sandbox: next })
            .then(function (res) {
                if (res && res.success && res.data) {
                    self.sandboxOn = res.data.sandbox !== false;
                    self.sandboxManaged = res.data.sandbox_managed || 'session';
                    self.sandboxRoot = res.data.sandbox_root || '';
                } else {
                    self.sandboxOn = !next; // 失败回滚
                }
                self.syncSandboxChip();
            }).catch(function () {
                self.sandboxOn = !next;
                self.syncSandboxChip();
            });
    };

    /* ---------- 目标循环（OPS goal_loop 对齐） ---------- */

    AgentChatApp.prototype.syncGoalChip = function () {
        if (!this.$goalChip) return;
        this.$goalChip.classList.toggle('on', !!this.goalLoop);
    };

    AgentChatApp.prototype.onGoalToggle = function () {
        this.goalLoop = !this.goalLoop;
        try { localStorage.setItem('agent_goal_loop', this.goalLoop ? '1' : '0'); } catch (e) {}
        this.syncGoalChip();
        // 目标循环显著影响 token 消耗——开关都给明确反馈，silent 高亮用户感知不到开了「烧钱模式」
        notify(this.goalLoop ? '目标循环已开启：将自动多轮推进直到达成，token 消耗显著增加' : '目标循环已关闭', this.goalLoop ? 'success' : 'info');
    };

    AgentChatApp.prototype.updateJumpBtn = function () {
        if (!this.$jumpWrap) return;
        const el = this.$msgs;
        const scrollable = el && (el.scrollHeight > el.clientHeight + 40);
        this.$jumpWrap.hidden = this._stickBottom !== false || !scrollable;
    };

    AgentChatApp.prototype.scrollBottom = function (force) {
        // 目标是内部滚动容器 #agentMessages；force=显式导航/发消息必到底，
        // 否则仅当用户本就贴底时跟随（上翻阅读不被流式内容拽走）
        if (!force && this._stickBottom === false) { this.updateJumpBtn(); return; }
        this.$msgs.scrollTop = this.$msgs.scrollHeight;
        this._stickBottom = true;
        this.updateJumpBtn();
    };

    AgentChatApp.prototype.appendMessage = function (role, content, opts) {
        opts = opts || {};
        const self = this;
        const wrap = el('div', 'ac-msg ac-msg-' + role);
        wrap._rawContent = content;
        if (opts.messageId) wrap.dataset.messageId = String(opts.messageId);
        if (role === 'user') {
            const bubble = el('div', 'ac-bubble-user', content);
            wrap.appendChild(bubble);
            const imgs = Array.isArray(opts.images) ? opts.images.filter(function (im) {
                return im && im.url && safeImgUrl(im.url);
            }) : [];
            if (imgs.length) {
                const box = el('div', 'ac-msg-imgs');
                imgs.forEach(function (im) {
                    const t = document.createElement('img');
                    t.className = 'ac-msg-img';
                    t.src = im.url;
                    t.alt = im.name || '';
                    t.title = im.name || '点击查看大图';
                    t.loading = 'lazy';
                    box.appendChild(t);
                });
                bubble.appendChild(box);
            }
        } else if (role === 'system') {
            // 协作回流/系统消息：独立样式，不走 assistant 头像气泡
            const shead = el('div', 'ac-sys-head', opts.meta || '系统');
            wrap.appendChild(shead);
            const smd = el('div', 'ac-md ac-sys-md');
            renderMarkdown(smd, content);
            wrap.appendChild(smd);
        } else {
            const head = el('div', 'ac-msg-head');
            head.appendChild(el('div', 'ac-avatar', 'W'));
            const meta = el('span', 'ac-msg-meta', opts.meta || '');
            head.appendChild(meta);
            wrap.appendChild(head);
            const md = el('div', 'ac-md');
            renderMarkdown(md, content);
            wrap.appendChild(md);
            // 职责边界拒绝标记 → 一键切换按钮
            const needCap = extractNeedCapability(content);
            if (needCap) this.renderCapabilitySwitch(md, needCap.cap, needCap.note);
        }
        // 消息级操作（OPS msg-actions 对齐）：仅对已落库消息（有 message_id）显示。
        // 流式回合的气泡落库 id 在回合结束后由 _backfillMsgActs 补挂。
        const mid = parseInt(wrap.dataset.messageId || '0', 10) || 0;
        if (mid > 0 && this.sessionId > 0) {
            this._attachMsgActs(wrap, role, mid, opts);
        }
        // 欢迎块让位（BUG-06）：有任何真实消息后折叠欢迎块——否则有历史的
        // 会话顶部永远白占 ~200px。新会话（无消息）时照常展示。
        if (this.$welcome && this.$welcome.parentNode === this.$col) {
            this.$welcome.style.display = 'none';
        }
        this.$col.appendChild(wrap);
        this._syncRetryVisibility();
        this.scrollBottom();
        return wrap;
    };

    /* 消息操作条挂载（复制/分叉/重新生成/回退）：appendMessage 落库消息直挂，
       流式气泡由 _backfillMsgActs 在回合落库后补挂——同一构建逻辑只此一份。 */
    AgentChatApp.prototype._attachMsgActs = function (wrap, role, mid, opts) {
        opts = opts || {};
        var self = this;
        if (wrap.querySelector('.ac-msg-acts')) return;
        const acts = el('div', 'ac-msg-acts');
        if (role === 'assistant') {
            const cp = el('button', 'ac-act', '复制');
            cp.type = 'button';
            cp.title = '复制消息内容';
            cp.addEventListener('click', function () {
                const txt = wrap._rawContent || '';
                const done = function () { cp.textContent = '已复制'; setTimeout(function () { cp.textContent = '复制'; }, 1200); };
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(txt).then(done).catch(function () { window.prompt('复制', txt); });
                } else { window.prompt('复制', txt); }
            });
            acts.appendChild(cp);
            const fk = el('button', 'ac-act', '⑂ 分叉');
            fk.type = 'button';
            fk.title = '从此条处分叉出新会话（原会话不变）';
            fk.addEventListener('click', function () {
                fk.disabled = true;
                apiPost(self.apiBase + '/fork', { session_id: self.sessionId, upto_message_id: mid })
                    .then(function (res) {
                        fk.disabled = false;
                        if (!res || !res.success || !(res.data && res.data.session_id)) {
                            notify((res && res.msg) || '分叉失败');
                            return;
                        }
                        self.loadSessions();
                        self.openSession(parseInt(res.data.session_id, 10));
                    }).catch(function () { fk.disabled = false; notify('分叉失败，请稍后重试'); });
            });
            acts.appendChild(fk);
            const rt = el('button', 'ac-act ac-act-retry', '重新生成');
            rt.type = 'button';
            rt.title = '撤销最后一轮，用相同内容重新生成回复';
            rt.addEventListener('click', function () { self.retryLastTurn(rt); });
            acts.appendChild(rt);
            // OPS「继续」对齐：finish=max_steps 标记的消息可一键续跑
            if (opts.finishMaxSteps) {
                const ct = el('button', 'ac-act', '▶ 继续');
                ct.type = 'button';
                ct.title = '以上下文继续推进（相当于发送「继续」）';
                ct.addEventListener('click', function () {
                    self.$input.value = '继续';
                    self.updateSendState();
                    self.send();
                });
                acts.appendChild(ct);
            }
        }
        const rw = el('button', 'ac-act ac-act-danger', '↩ 回退到此处');
        rw.type = 'button';
        rw.title = '保留此条及以前的消息，删除其后全部内容';
        rw.addEventListener('click', function () {
            // BUG-42：原生 confirm → agentConfirm 非阻塞弹层
            window.agentConfirm('将保留此条及以前的消息，删除其后全部对话（不可恢复），继续？', function () {
                apiPost(self.apiBase + '/rewind', { session_id: self.sessionId, upto_message_id: mid })
                    .then(function (res) {
                        if (!res || !res.success) { notify((res && res.msg) || '回退失败'); return; }
                        self.openSession(self.sessionId);
                        self.loadSessions();
                    }).catch(function () { notify('回退失败，请稍后重试'); });
            });
        });
        acts.appendChild(rw);
        wrap.appendChild(acts);
    };

    /* BUG-29：流式回合气泡操作条补挂。流式渲染的 user/assistant 气泡在创建时
       没有 message_id（服务端回合结束才落库）——复制/分叉/重新生成/回退四个
       操作对新会话首轮永不可见，用户必须手动刷新才有操作入口（2026-11-29 实测）。
       回合落库后（_patchLastTurnUsage 已拉最近历史）按 DOM 顺序匹配本回合新消息，
       把 message_id 与操作条补挂到无 id 气泡上。匹配按序不回溯：同 role 的落库
       消息与 DOM 气泡一一对应；内容不一致时保守跳过（不挂错比没挂上更糟）。 */
    AgentChatApp.prototype._backfillMsgActs = function (list) {
        if (!this.$col || !Array.isArray(list) || !list.length) return;
        var orphans = [...this.$col.querySelectorAll('.ac-msg')].filter(function (w) {
            return !(parseInt(w.dataset.messageId || '0', 10) > 0);
        });
        if (!orphans.length) return;
        var mark = parseInt(this._turnMsgMark || 0, 10);
        // 本回合落库的消息（id > 水位），跳过空正文占位（流式工具回合的 assistant 空行）
        var persisted = list.filter(function (m) {
            return parseInt(m.message_id || 0, 10) > mark
                && (m.role === 'user' || m.role === 'assistant')
                && String(m.content || '').trim() !== '';
        });
        if (!persisted.length) return;
        var pi = persisted.length - 1;
        for (var oi = orphans.length - 1; oi >= 0 && pi >= 0; oi--) {
            var wrap = orphans[oi];
            var m = persisted[pi];
            var role = wrap.classList.contains('ac-msg-assistant') ? 'assistant'
                : (wrap.classList.contains('ac-msg-user') ? 'user' : null);
            if (!role || m.role !== role) continue;
            // 内容一致性校验：user 气泡有 _rawContent 精确比对；assistant 流式气泡
            // 无原文记录，按序匹配即可（同回合同 role 在 DOM 与 DB 顺序一致）
            if (role === 'user' && typeof wrap._rawContent === 'string' && wrap._rawContent
                && wrap._rawContent !== String(m.content || '')) continue;
            var mid = parseInt(m.message_id || 0, 10);
            wrap.dataset.messageId = String(mid);
            if (role === 'assistant') wrap._rawContent = String(m.content || '');
            var opts = {};
            if (m.meta_json) {
                try {
                    var meta = typeof m.meta_json === 'string' ? JSON.parse(m.meta_json) : m.meta_json;
                    if (meta && meta.finish === 'max_steps') opts.finishMaxSteps = true;
                } catch (e) {}
            }
            if (this.sessionId > 0) this._attachMsgActs(wrap, role, mid, opts);
            pi--;
        }
        this._syncRetryVisibility();
    };

    /* 「重新生成」只允许最后一条助手回复（OPS i===lastAi 口径）：
       每次追加消息后重算可见性 */
    /* token 紧凑格式：856 → "856"，1534 → "1.5k" */
    AgentChatApp.prototype._fmtTok = function (n) {
        n = parseInt(n, 10) || 0;
        if (n >= 1000000) return (n / 1000000).toFixed(1).replace(/\.0$/, '') + 'M';
        if (n >= 1000) return (n / 1000).toFixed(1).replace(/\.0$/, '') + 'k';
        return String(n);
    };

    AgentChatApp.prototype._syncRetryVisibility = function () {
        if (!this.$col) return;
        const msgs = this.$col.querySelectorAll('.ac-msg');
        const last = msgs.length ? msgs[msgs.length - 1] : null;
        this.$col.querySelectorAll('.ac-act-retry').forEach(function (b) {
            const wrap = b.closest('.ac-msg');
            b.style.display = (wrap === last && wrap.classList.contains('ac-msg-assistant')) ? '' : 'none';
        });
    };

    /* 重新生成上一轮：拉服务端历史取最后一条 user 消息（含图片/提及）→
       rewind 删掉最后一问一答 → 用原内容重发（OPS send(true) 对齐） */
    AgentChatApp.prototype.retryLastTurn = function (btn) {
        const self = this;
        // 会话忙碌拦截必须在 rewind 之前——否则会先删掉上一轮再发送失败
        if (this.sending || !this.sessionId || this._sessionBusyHint()) return;
        btn.disabled = true;
        apiGet(this.apiBase + '/history?session_id=' + this.sessionId + '&limit=1000')
            .then(function (res) {
                const list = (res && res.data && res.data.messages) || [];
                let lastUser = null;
                for (let i = list.length - 1; i >= 0; i--) {
                    if (list[i].role === 'user') { lastUser = list[i]; break; }
                }
                if (!lastUser) { notify('未找到可重发的用户消息'); return null; }
                let imgs = null, mentions = null;
                try {
                    const meta = typeof lastUser.meta_json === 'string' ? JSON.parse(lastUser.meta_json) : (lastUser.meta_json || {});
                    imgs = Array.isArray(meta.images) && meta.images.length ? meta.images : null;
                    mentions = Array.isArray(meta.mentions) && meta.mentions.length ? meta.mentions : null;
                } catch (e) { /* meta 解析失败按纯文本重发 */ }
                return apiPost(self.apiBase + '/rewind', { session_id: self.sessionId }).then(function (rw) {
                    if (!rw || !rw.success) { notify((rw && rw.msg) || '回退失败'); return null; }
                    return {
                        content: lastUser.content || '',
                        images: imgs,
                        mentions: mentions,
                    };
                });
            })
            .then(function (payload) {
                btn.disabled = false;
                if (!payload) return;
                const text = payload.content || '';
                const imgs = payload.images || [];
                if (!text.trim() && !imgs.length) { notify('最后一条消息为空，无法重发'); return; }
                // 必须等历史重载完成再追加/发送，否则 openSession 的 clearMessages 会抹掉新气泡
                Promise.resolve(self.openSession(self.sessionId)).then(function () {
                    self.appendMessage('user', text || '（图片）', { images: imgs });
                    self.scrollBottom(true);
                    self.sending = true;
                    self.$send.disabled = true;
                    self.$stop.classList.add('show');
                    self.startChatTurn(text || '请分析我发送的图片', payload.mentions, imgs.length ? imgs : null)
                        .catch(function (err) {
                            self.sending = false;
                            self.$stop.classList.remove('show');
                            self.updateSendState();
                            self.appendMessage('assistant', t('sendFailed', 'Send failed: ') + (err && err.message ? err.message : String(err)));
                        });
                }).catch(function (e) {
                    // 会话重开失败（网络/权限）：历史已回退但新消息未追加未重发——明确告知手动重发
                    self.appendMessage('assistant', t('retryReopenFailed', 'Retry failed: ') + (e && e.message ? e.message : String(e))
                        + '。' + t('retryManualHint', 'The previous round was rolled back; please resend manually.'));
                    notify(t('retryReopenFailed', 'Retry failed') + '：' + (e && e.message ? e.message : String(e)));
                });
            })
            .catch(function () { btn.disabled = false; notify('重新生成失败，请稍后重试'); });
    };

    /* ---------- 图片灯箱（markdown 图/用户图统一入口） ---------- */

    AgentChatApp.prototype.openLightbox = function (src, caption) {
        let box = document.getElementById('agentLightbox');
        if (!box) {
            box = el('div', 'ac-lightbox');
            box.id = 'agentLightbox';
            box.innerHTML = '<div class="ac-lb-backdrop"></div>'
                + '<figure class="ac-lb-card"><img class="ac-lb-img" alt=""><figcaption class="ac-lb-cap"></figcaption>'
                + '<button type="button" class="ac-lb-close" title="关闭 (Esc)">×</button></figure>';
            box.querySelector('.ac-lb-backdrop').addEventListener('click', function () { box.hidden = true; });
            box.querySelector('.ac-lb-close').addEventListener('click', function () { box.hidden = true; });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') { const b = document.getElementById('agentLightbox'); if (b) b.hidden = true; }
            });
            document.body.appendChild(box);
        }
        const img = box.querySelector('.ac-lb-img');
        const cap = box.querySelector('.ac-lb-cap');
        img.src = src;
        img.alt = caption || '';
        cap.textContent = caption || '';
        cap.style.display = caption ? '' : 'none';
        box.hidden = false;
    };

    AgentChatApp.prototype.onLightboxClick = function (e) {
        const t = e.target;
        if (t && t.tagName === 'IMG' && (t.classList.contains('ac-md-img') || t.classList.contains('ac-msg-img'))) {
            e.preventDefault();
            this.openLightbox(t.src, t.alt || '');
        }
    };

    AgentChatApp.prototype.appendEvent = function (kind, labelHtml) {
        if (!this._turnVisible()) return null; // 查看其他会话时抑制回合事件流
        // labelHtml: {text, code} —— code 渲染为等宽标签
        const row = el('div', 'ac-event ac-event--' + (kind || 'tool'));
        row.appendChild(el('span', 'ac-event-dot'));
        const body = el('span');
        body.appendChild(document.createTextNode(labelHtml.text || ''));
        if (labelHtml.code) body.appendChild(el('code', null, labelHtml.code));
        row.appendChild(body);
        this.$col.appendChild(row);
        this.scrollBottom();
        return row;
    };

    /* ---------- 任务清单面板（OPS todo 对齐：todo.write 工具驱动） ---------- */

    AgentChatApp.prototype.setTodos = function (items) {
        this.todos = Array.isArray(items) ? items : [];
        this.renderTodoPanel();
    };

    /* 任务清单面板（Claude Code 风格，2026-12-04 重设计）：
       默认紧凑单行——图标 + done/total 计数 + 进行中任务摘要一行，点击展开全部；
       完成项折叠进「已完成 N」分组行（默认收起），不再满屏删除线噪声。
       关键：面板不再抢消息流顶部大块空间，长清单无半行裁剪。 */
    AgentChatApp.prototype.renderTodoPanel = function () {
        var panel = this.$todoPanel;
        if (!panel) return;
        var items = this.todos || [];
        if (!items.length) { panel.hidden = true; panel.innerHTML = ''; return; }
        var self = this;
        var done = items.filter(function (t) { return t.status === 'completed'; }).length;
        var doingItems = items.filter(function (t) { return t.status === 'in_progress'; });
        var pendItems = items.filter(function (t) { return t.status !== 'completed' && t.status !== 'in_progress'; });
        var doneItems = items.filter(function (t) { return t.status === 'completed'; });
        var cur = doingItems[0] || null;
        panel.innerHTML = '';
        if (this._todoExpanded === undefined) this._todoExpanded = false;
        if (this._todoDoneOpen === undefined) this._todoDoneOpen = false;

        // —— 紧凑头行（恒可见，点击切换展开）——
        var head = el('div', 'ac-todo-head');
        head.setAttribute('role', 'button');
        head.setAttribute('tabindex', '0');
        var caret = el('span', 'ac-todo-caret', this._todoExpanded ? '▾' : '▸');
        head.appendChild(caret);
        head.appendChild(el('span', 'ac-todo-count', '任务 ' + done + '/' + items.length));
        if (cur) {
            var curSpan = el('span', 'ac-todo-cur', String(cur.content || ''));
            curSpan.title = String(cur.content || '');
            head.appendChild(curSpan);
        } else if (done === items.length) {
            head.appendChild(el('span', 'ac-todo-cur alldone', '全部完成'));
        } else {
            head.appendChild(el('span', 'ac-todo-cur idle', '待开始'));
        }
        panel.appendChild(head);

        var toggle = function () {
            self._todoExpanded = !self._todoExpanded;
            self.renderTodoPanel();
        };
        head.addEventListener('click', toggle);
        head.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); toggle(); }
        });

        // —— 展开态明细 ——
        if (this._todoExpanded) {
            var list = el('div', 'ac-todo-list');
            var mkRow = function (t) {
                var st = t.status || 'pending';
                var cls = st === 'completed' ? 'done' : (st === 'in_progress' ? 'doing' : '');
                var mk = st === 'completed' ? '✓' : (st === 'in_progress' ? '◐' : '○');
                var row = el('div', 'ac-todo-item ' + cls);
                row.appendChild(el('span', 'mk', mk));
                var tx = el('span', 'tx', String(t.content || ''));
                tx.title = String(t.content || '');
                row.appendChild(tx);
                return row;
            };
            doingItems.concat(pendItems).forEach(function (t) { list.appendChild(mkRow(t)); });
            // 完成项分组（默认收起）
            if (doneItems.length) {
                var dHead = el('div', 'ac-todo-donehead');
                dHead.setAttribute('role', 'button');
                dHead.setAttribute('tabindex', '0');
                dHead.appendChild(el('span', 'ac-todo-caret', this._todoDoneOpen ? '▾' : '▸'));
                dHead.appendChild(el('span', null, '已完成 ' + doneItems.length));
                list.appendChild(dHead);
                var dToggle = function () {
                    self._todoDoneOpen = !self._todoDoneOpen;
                    self.renderTodoPanel();
                };
                dHead.addEventListener('click', dToggle);
                dHead.addEventListener('keydown', function (ev) {
                    if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); dToggle(); }
                });
                if (this._todoDoneOpen) {
                    doneItems.forEach(function (t) { list.appendChild(mkRow(t)); });
                }
            }
            panel.appendChild(list);
        }
        panel.hidden = false;
    };

    /* ---------- 工具调用过程块（OPS toolsBlockHtml 对齐：LangChain 链式步骤） ---------- */

    AgentChatApp.prototype.ensureToolsBlock = function () {
        if (this.activeTools) return this.activeTools;
        const wrap = el('details', 'ac-tools');
        wrap.open = true;
        const sum = el('summary');
        this.activeToolsLabel = el('span', 'ac-tools-label', t('toolsRunning', '正在调用工具…'));
        sum.appendChild(this.activeToolsLabel);
        this.activeToolsCnt = el('span', 'ac-tools-cnt', '');
        sum.appendChild(this.activeToolsCnt);
        wrap.appendChild(sum);
        this.activeToolsSteps = {};
        this.activeToolsRunning = 0;
        this._toolAnonSeq = 0;
        this.$col.appendChild(wrap);
        this.activeTools = wrap;
        this.scrollBottom();
        return wrap;
    };

    AgentChatApp.prototype._updateToolsLabel = function () {
        if (!this.activeToolsLabel) return;
        const total = this.activeToolsSteps ? Object.keys(this.activeToolsSteps).length : 0;
        if ((this.activeToolsRunning || 0) > 0) {
            this.activeToolsLabel.textContent = t('toolsRunning', '正在调用工具…');
        } else {
            this.activeToolsLabel.textContent = t('toolsDone', '工具调用') + ' · ' + total + ' ' + t('toolsSteps', '步');
        }
        if (this.activeToolsCnt) this.activeToolsCnt.textContent = total > 0 ? String(total) : '';
    };

    /* BUG-143：外溢/钳制信封识别——spilled（全文落盘）与 clamped（截断）载荷
       在步骤卡上渲染人性化摘要而不是裸 JSON 信封 */
    AgentChatApp.prototype._spillEnvelopeInfo = function (raw) {
        let obj = raw;
        if (typeof raw === 'string') {
            if (raw.indexOf('__spilled') < 0 && raw.indexOf('__clamped') < 0) return null;
            try { obj = JSON.parse(raw); } catch (e) { return null; }
        }
        if (!obj || typeof obj !== 'object') return null;
        if (!obj.__spilled && !obj.__clamped) return null;
        const bytes = parseInt(obj.original_bytes || 0, 10) || 0;
        const kb = bytes >= 1024 ? (bytes / 1024).toFixed(bytes >= 10240 ? 0 : 1) + 'KB' : bytes + 'B';
        return {
            spilled: !!obj.__spilled,
            bytes: bytes,
            kb: kb,
            artifact: typeof obj.artifact === 'string' ? obj.artifact : '',
            note: typeof obj.note === 'string' ? obj.note : '',
            preview: typeof obj.preview === 'string' ? obj.preview : ''
        };
    };

    AgentChatApp.prototype.toolArgsBrief = function (argsRaw) {
        let obj = argsRaw;
        if (typeof argsRaw === 'string') {
            try { obj = JSON.parse(argsRaw); } catch (e) { obj = null; }
        }
        if (obj && typeof obj === 'object' && !Array.isArray(obj)) {
            const spill = this._spillEnvelopeInfo(obj);
            if (spill) {
                return (spill.spilled ? '（大参数已落盘 ' + spill.kb + '）' : '（大参数已截断 ' + spill.kb + '）');
            }
            const parts = [];
            for (const k in obj) {
                if (!Object.prototype.hasOwnProperty.call(obj, k)) continue;
                let v = obj[k];
                if (typeof v === 'object' && v !== null) {
                    try { v = JSON.stringify(v); } catch (e2) { v = String(v); }
                }
                v = String(v).replace(/\s+/g, ' ');
                if (v.length > 60) v = v.slice(0, 60) + '…';
                parts.push(k + '=' + v);
                if (parts.length >= 4) break;
            }
            const s = parts.join(', ');
            return s.length > 160 ? s.slice(0, 160) + '…' : s;
        }
        const s = typeof argsRaw === 'string' ? argsRaw : JSON.stringify(argsRaw);
        return String(s || '').replace(/\s+/g, ' ').slice(0, 120);
    };

    AgentChatApp.prototype._toolResultParts = function (p) {
        if (p && p.success === false) {
            const err = String((p && p.error) || 'error');
            return { ok: false, brief: err.replace(/\s+/g, ' ').slice(0, 120), detail: err };
        }
        const raw = p ? p.result : null;
        let text = '';
        if (typeof raw === 'string') text = raw;
        else if (raw !== null && raw !== undefined) {
            try { text = JSON.stringify(raw, null, 2); } catch (e) { text = String(raw); }
        }
        if (!text) text = '(empty)';
        // BUG-143：外溢/钳制结果信封——摘要行说人话，详情保留预览+落盘路径
        const spill = this._spillEnvelopeInfo(text);
        if (spill) {
            const head = (spill.spilled ? '（大结果已落盘 ' + spill.kb : '（大结果已截断 ' + spill.kb) + (spill.artifact ? '：' + spill.artifact : '') + '）';
            const pv = spill.preview.replace(/\s+/g, ' ').trim().slice(0, 80);
            return {
                ok: true,
                brief: head + (pv ? ' ' + pv + '…' : ''),
                detail: head + '\n\n' + spill.preview + (spill.note ? '\n\n' + spill.note : '')
            };
        }
        const flat = text.replace(/\s+/g, ' ').trim();
        return {
            ok: true,
            brief: flat.length > 120 ? flat.slice(0, 120) + '…' : flat,
            detail: text.length > 4000 ? text.slice(0, 4000) + '\n…' : text,
        };
    };

    AgentChatApp.prototype._toolArgsDetail = function (argsRaw) {
        const spill = this._spillEnvelopeInfo(argsRaw);
        if (spill) {
            return (spill.spilled ? '大参数已落盘（' + spill.kb + '）' : '大参数已截断（' + spill.kb + '）')
                + (spill.artifact ? '\n落盘路径：' + spill.artifact : '')
                + '\n\n—— 预览 ——\n' + spill.preview
                + (spill.note ? '\n\n' + spill.note : '');
        }
        let text = '';
        if (typeof argsRaw === 'string') {
            text = argsRaw;
            try {
                const o = JSON.parse(argsRaw);
                text = JSON.stringify(o, null, 2);
            } catch (e) {}
        } else if (argsRaw !== null && argsRaw !== undefined) {
            try { text = JSON.stringify(argsRaw, null, 2); } catch (e) { text = String(argsRaw); }
        }
        if (!text || text === '{}' || text === 'null') text = '(无参数)';
        return text.length > 4000 ? text.slice(0, 4000) + '\n…' : text;
    };

    /* OpenAI 线协议工具名解码（与 OpenAiProvider.decodeToolName 同构）：
       编码规则 _→_x5f_、非[a-z0-9-]→_x<hex>_；存储的 tool_calls 用线协议名（org_x2e_route），
       工具结果行 tool_name 用解码名（org.route）——统一解码后按名兜底匹配才真正可用，
       且用户看到的始终是 org.route 而非内部编码（2026-11-26 PM 验收发现） */
    AgentChatApp.prototype.decodeToolNameWire = function (name) {
        return String(name || '').replace(/_x([0-9a-f]{2})_/g, function (m, h) {
            return String.fromCharCode(parseInt(h, 16));
        });
    };

    AgentChatApp.prototype.appendToolStep = function (p) {
        const block = this.ensureToolsBlock();
        const pSafe = p || {};
        const name = this.decodeToolNameWire(pSafe.skill_code || pSafe.tool_name || 'tool');
        const id = String(pSafe.tool_call_id || ('anon-' + (++this._toolAnonSeq)));
        const step = el('details', 'ac-tstep');
        step.open = true;
        const sum = el('summary');
        sum.appendChild(el('span', 'ac-ts-ic ac-ts-run', '◌'));
        sum.appendChild(el('span', 'ac-ts-nm', name));
        const brief = this.toolArgsBrief(pSafe.arguments);
        const rs = el('span', 'ac-ts-rs', brief);
        if (brief) rs.title = brief;
        sum.appendChild(rs);
        step.appendChild(sum);
        step.appendChild(el('pre', 'ac-ts-detail', this._toolArgsDetail(pSafe.arguments)));
        // 运行中只展开最新一步
        block.querySelectorAll('.ac-tstep').forEach(function (s) { s.open = false; });
        step.open = true;
        block.appendChild(step);
        const ic = step.querySelector('.ac-ts-ic');
        const rsEl = step.querySelector('.ac-ts-rs');
        var stepObj = {
            root: step, ic: ic, rs: rsEl,
            name: name, args: pSafe.arguments, argsBrief: brief,
            running: true,
        };
        this.activeToolsSteps[id] = stepObj;
        if (!this._histSteps) this._histSteps = {};
        this._histSteps[id] = stepObj;
        this.activeToolsRunning++;
        this._updateToolsLabel();
        this.scrollBottom();
        return step;
    };

    AgentChatApp.prototype.resolveToolStep = function (p) {
        const pSafe = p || {};
        let st = null;
        const id = String(pSafe.tool_call_id || '');
        // 查找链：活跃块精确 → 持久表精确（迟到结果回写已收尾步骤）→ 活跃块按名兜底 → 补建孤立卡
        // （共享实例会话里系统注入/他任务消息穿插，结果不再紧跟调用——2026-11-26 实测
        //   测试工程师实例会话工具卡全显「null → 结果」，根因=迟到结果被当孤儿新建了无参卡）
        if (id && this.activeToolsSteps && this.activeToolsSteps[id]) st = this.activeToolsSteps[id];
        if (!st && id && this._histSteps && this._histSteps[id]) st = this._histSteps[id];
        if (!st && this.activeToolsSteps) {
            const code = pSafe.skill_code || '';
            for (const k in this.activeToolsSteps) {
                const s = this.activeToolsSteps[k];
                if (s && s.running && s.name === code) { st = s; break; }
            }
        }
        if (!st) {
            const fakeId = id || ('late-' + Date.now());
            this.appendToolStep({
                tool_call_id: fakeId,
                skill_code: pSafe.skill_code,
                arguments: null,
            });
            st = (this.activeToolsSteps && this.activeToolsSteps[fakeId])
                || (this._histSteps && this._histSteps[fakeId])
                || null;
        }
        if (!st) return;
        const r = this._toolResultParts(pSafe);
        if (st.running) {
            st.running = false;
            this.activeToolsRunning = Math.max(0, (this.activeToolsRunning || 0) - 1);
        }
        st.ic.className = 'ac-ts-ic ' + (r.ok ? 'ac-ts-ok' : 'ac-ts-ng');
        st.ic.textContent = r.ok ? '✓' : '✗';
        const argsPart = st.argsBrief || '';
        const joined = argsPart + (argsPart && r.brief ? ' → ' : '') + r.brief;
        st.rs.textContent = joined;
        if (joined) st.rs.title = joined;
        st.root.querySelector('.ac-ts-detail').textContent =
            this._toolArgsDetail(st.args) + '\n\n—— 结果 ——\n' + r.detail;
        this._updateToolsLabel();
        this.scrollBottom();
    };

    AgentChatApp.prototype.finalizeToolsBlock = function () {
        if (!this.activeTools) return;
        if (this.activeToolsSteps) {
            for (const k in this.activeToolsSteps) {
                const s = this.activeToolsSteps[k];
                if (s && s.running) {
                    s.running = false;
                    s.ic.className = 'ac-ts-ic ac-ts-ng';
                    s.ic.textContent = '–';
                    const tNoResult = t('toolNoResult', '(未返回结果)');
                    const cur = s.rs.textContent || '';
                    s.rs.textContent = cur + (cur ? ' → ' : '') + tNoResult;
                }
            }
        }
        this.activeToolsRunning = 0;
        this._updateToolsLabel();
        this.activeTools = null;
        this.activeToolsSteps = null;
        this.activeToolsLabel = null;
        this.activeToolsCnt = null;
    };

    /* ---------- 工具级审批卡 ---------- */

    AgentChatApp.prototype.appendApprovalCard = function (p) {
        const self = this;
        const isPermission = p.kind === 'permission';
        const card = el('div', 'ac-approval');
        card.dataset.reqId = p.req_id || '';
        const title = el('div', 'ac-approval-title');
        title.appendChild(el('span', 'ac-approval-dot'));
        title.appendChild(document.createTextNode(isPermission ? '权限不足，需要授权：' : '工具调用需要批准：'));
        title.appendChild(el('code', null, p.skill_code || ''));
        // 倒计时（BUG-100 UX 立法）：引擎死亡窗口 120s 此前完全不可见——多卡齐发时
        // 用户还在读第一张，后面的已静默超时（生产实证 57 timeout vs 2 approved）。
        // SSE/历史补回两侧均下发 timeout 剩余秒数；归零本地结算「已超时」防死卡
        // 永远呈现可点假象（引擎侧已无人消费，点了也是空操作）。
        var cdSec = parseInt(p.timeout, 10);
        var cdEl = null;
        if (cdSec > 0) {
            cdEl = el('span', 'ac-approval-cd', '剩余 ' + cdSec + 's');
            title.appendChild(cdEl);
        }
        card.appendChild(title);
        if (cdEl) {
            (function (countdownEl, reqId) {
                var left = cdSec;
                var timer = setInterval(function () {
                    if (!countdownEl.isConnected || countdownEl.closest('.ac-approval.done')) {
                        clearInterval(timer);
                        return;
                    }
                    left -= 1;
                    if (left <= 0) {
                        clearInterval(timer);
                        self.resolveApprovalCard(reqId, 'timeout');
                        return;
                    }
                    countdownEl.textContent = '剩余 ' + left + 's';
                }, 1000);
            })(cdEl, p.req_id);
        }
        // 权限审批卡（2026-12-01 立法「智能体要授权没询问」）：授权范围=
        // missing_grants 建议授权串逐条展示——用户批准前必须看得见「放行的是什么」。
        if (isPermission && Array.isArray(p.missing_grants) && p.missing_grants.length) {
            const grantsBox = el('div', 'ac-approval-grants');
            grantsBox.appendChild(el('div', 'ac-approval-grants-label', '授权范围（本会话级，永久修复请调整角色权限）：'));
            p.missing_grants.forEach(function (g) {
                grantsBox.appendChild(el('code', 'ac-approval-grant', String(g)));
            });
            card.appendChild(grantsBox);
        }
        let argsText = '';
        try {
            argsText = typeof p.arguments === 'string' ? p.arguments : JSON.stringify(p.arguments, null, 2);
        } catch (e) { argsText = String(p.arguments || ''); }
        if (argsText && argsText !== '{}') {
            card.appendChild(el('div', 'ac-approval-args', argsText.length > 800 ? argsText.slice(0, 800) + '…' : argsText));
        }
        const actions = el('div', 'ac-approval-actions');
        const mk = function (cls, label, decision) {
            const b = el('button', cls, label);
            b.type = 'button';
            b.addEventListener('click', function () {
                actions.querySelectorAll('button').forEach(function (x) { x.disabled = true; });
                apiPost(this.apiBase + '/tool-approval', { req_id: p.req_id, decision: decision }).then(function (res) {
                    if (res && res.success) {
                        // 本地即时结算卡片（SSE approval_result 随后到达时幂等跳过）；
                        // 历史补回的审批卡可能没有活跃回合，SSE 不会再来——本地结算是唯一反馈
                        self.resolveApprovalCard(p.req_id, decision);
                    } else {
                        actions.querySelectorAll('button').forEach(function (x) { x.disabled = false; });
                    }
                }).catch(function () {
                    actions.querySelectorAll('button').forEach(function (x) { x.disabled = false; });
                });
            }.bind(this));
            actions.appendChild(b);
        }.bind(this);
        mk('ac-ap-ok', isPermission ? '授权一次' : '允许', 'approved');
        mk('ac-ap-always', isPermission ? '本会话授权' : '始终允许', 'always');
        mk('ac-ap-no', '拒绝', 'denied');
        card.appendChild(actions);
        this.$col.appendChild(card);
        this.scrollBottom();
        // BUG-299（2026-12-02 R180）：审批唤回三通道——7 天审批卡 94%（63/67）
        // 超时死亡的交互层根因：卡片只在消息流内静默出现，用户切走标签页/起身
        // 倒水即永远不知道有卡在等，120s 引擎死亡窗口纯烧。三通道按打扰度分层：
        // 提示音（轻，前台也有用——上翻阅读时听得到）+标题闪烁（仅后台）+
        // 桌面通知（仅后台，权限懒请求）。
        this.approvalAttentionStart(p);
    };

    /* 审批注意力唤回：提示音/标题闪烁/桌面通知三通道。
       停闪时机：用户回前台（interval 自检）或全部卡片结算（resolveApprovalCard 调 stop）。 */
    AgentChatApp.prototype.approvalAttentionStart = function (p) {
        const self = this;
        // ① 提示音：双音 triangle 轻提示（0.05 峰值音量），3s 节流防多卡连发轰炸；
        //    浏览器自动播放策略拒绝时静默跳过——另两通道兜底。
        try {
            if (!this._apprBeepAt || Date.now() - this._apprBeepAt > 3000) {
                this._apprBeepAt = Date.now();
                const AC = window.AudioContext || window.webkitAudioContext;
                if (AC) {
                    const ac = this._apprAC || (this._apprAC = new AC());
                    if (ac.state === 'suspended') ac.resume();
                    [880, 660].forEach(function (freq, i) {
                        const osc = ac.createOscillator(), g = ac.createGain();
                        osc.type = 'triangle'; osc.frequency.value = freq;
                        const t0 = ac.currentTime + i * 0.18;
                        g.gain.setValueAtTime(0.0001, t0);
                        g.gain.exponentialRampToValueAtTime(0.05, t0 + 0.02);
                        g.gain.exponentialRampToValueAtTime(0.0001, t0 + 0.16);
                        osc.connect(g); g.connect(ac.destination);
                        osc.start(t0); osc.stop(t0 + 0.18);
                    });
                }
            }
        } catch (eAudio) {}
        if (!document.hidden) return;
        // ② 桌面通知：仅后台打扰；权限懒请求（首张卡语境明确，通过率远高于裸要权限）
        if (window.Notification) {
            const fire = function () {
                try {
                    const n = new Notification(t('approval_notice_title', '智能体需要你的批准'), {
                        body: String(p.skill_code || '') + ' — ' + t('approval_notice_body', '点击查看，{s} 秒内有效').replace('{s}', String(parseInt(p.timeout, 10) || 120)),
                        tag: 'agent-approval-' + (p.req_id || '')
                    });
                    n.onclick = function () { window.focus(); n.close(); };
                } catch (eN) {}
            };
            if (Notification.permission === 'granted') fire();
            else if (Notification.permission === 'default') {
                Notification.requestPermission().then(function (r) { if (r === 'granted') fire(); });
            }
        }
        // ③ 标题闪烁：仅后台；回前台即自停
        if (this._apprFlash) return;
        if (!this._apprBaseTitle) this._apprBaseTitle = document.title;
        const flashText = t('approval_flash', '【待审批】');
        let flag = false;
        this._apprFlash = setInterval(function () {
            flag = !flag;
            document.title = (flag ? flashText + ' ' : '') + self._apprBaseTitle;
            if (!document.hidden) self.approvalAttentionStop();
        }, 1000);
    };

    AgentChatApp.prototype.approvalAttentionStop = function () {
        if (this._apprFlash) { clearInterval(this._apprFlash); this._apprFlash = null; }
        if (this._apprBaseTitle) { document.title = this._apprBaseTitle; }
    };

    AgentChatApp.prototype.resolveApprovalCard = function (reqId, decision) {
        const cards = this.$col.querySelectorAll('.ac-approval');
        cards.forEach(function (c) {
            if (c.dataset.reqId === reqId && !c.classList.contains('done')) {
                c.classList.add('done');
                const label = { approved: '已允许', always: '已始终允许', denied: '已拒绝', timeout: '已超时' }[decision] || decision;
                const t = el('div', 'ac-approval-title');
                t.textContent = '✔ ' + label;
                c.insertBefore(t, c.firstChild);
            }
        });
        // 全部结算后停止唤回（无卡可批还闪标题是噪音）
        if (!this.$col.querySelector('.ac-approval:not(.done)')) {
            this.approvalAttentionStop();
        }
    };


    /* ---------- 选择问题人性化引用 ----------
       LLM 原文常带 node_key/deliverable_id 等技术编号。卡片层把其转成人可读汇报：
       节点编号隐藏为“该节点”（原值进 title），交付物渲染成可点击 chip 并异步换成名称。 */
    AgentChatApp.prototype.humanizeChoiceQuestionText = function (text) {
        var out = String(text || '');
        out = out.replace(/节点\s*\d+:[A-Za-z0-9_-]+\s*已闭环（deliverable_id\s*=\s*(\d+)\s*已\s*published）/g,
            function (_, id) { return '该节点已完成，产出 [DLV:' + id + '] 已发布'; });
        out = out.replace(/剩余\s*(\d+)\s*个占位符交付物（deliverable_id\s+([0-9]+(?:\s*[\/、,，]\s*[0-9]+)*)\s*，内容均["“]收到["”]）如何处理[?？]?/g,
            function (_, count, ids) {
                var chips = ids.split(/[\/、,，\s]+/).filter(Boolean).map(function (id) { return '[DLV:' + id + ']'; }).join(' ');
                return '还有 ' + count + ' 个占位产出（内容都只是“收到”）需要处理：' + chips + '。你希望怎么处理？';
            });
        out = out.replace(/节点\s*\d+:[A-Za-z0-9_-]+/g, '该节点');
        out = out.replace(/deliverable_id\s*=\s*(\d+)/g, '[DLV:$1]');
        out = out.replace(/deliverable_id\s+(\d+)/g, '[DLV:$1]');
        out = out.replace(/\bpublished\b/g, '已发布').replace(/\barchived\b/g, '已归档');
        return out;
    };

    AgentChatApp.prototype.appendHumanizedChoiceText = function (parent, text) {
        var human = this.humanizeChoiceQuestionText(text);
        var re = /\[DLV:(\d+)\]/g, pos = 0, m;
        while ((m = re.exec(human))) {
            if (m.index > pos) parent.appendChild(document.createTextNode(human.slice(pos, m.index)));
            var id = m[1];
            var a = el('a', 'ac-choice-dlv', '📄 查看交付物');
            a.href = '/agent/frontend/team?view=deliverables&dlv=' + encodeURIComponent(id);
            a.target = '_blank';
            a.title = '点击查看交付物详情';
            a.dataset.dlvId = id;
            parent.appendChild(a);
            pos = m.index + m[0].length;
        }
        if (pos < human.length) parent.appendChild(document.createTextNode(human.slice(pos)));
        this.enrichChoiceDeliverableLinks(parent);
    };

    AgentChatApp.prototype.enrichChoiceDeliverableLinks = function (parent) {
        parent.querySelectorAll('.ac-choice-dlv').forEach(function (a) {
            var id = a.dataset.dlvId;
            apiGet('/agent/api/v1/deliverable/detail?id=' + encodeURIComponent(id)).then(function (res) {
                var d = res && res.success && res.data ? (res.data.deliverable || res.data) : null;
                if (!d) return;
                var icon = d.type === 'video' ? '🎬' : (d.type === 'image' ? '🖼' : '📄');
                var name = d.name || d.title || '';
                a.textContent = icon + ' ' + (name ? '《' + name + '》' : '查看交付物');
                a.title = '类型：' + (d.type || '未知') + ' · 状态：' + (d.status || '未知') + '，点击查看';
            }).catch(function () {});
        });
    };

    AgentChatApp.prototype.humanizeChoiceRoleName = function (name) {
        var raw = String(name || '').trim();
        // acc063322/gap070007 这类自动生成后缀不是用户语言；hover 仍保留完整技术名
        return raw.replace(/-(?:acc|gap|test|tmp)?\d{6,}$/i, '') || raw || '智能体';
    };

    /* ---------- 选择问题卡（chat.ask） ---------- */

    /* meta: {question_id, asker, questions[], status, answers, answer_text, reply_to}
       交互：单题卡点选项即提交；多题卡点选+自定义后「提交回答」。 */
    /* 检测 chat.ask v2 schema：任一题目带 category/allow_attach/custom_multiline，
       或任一选项带 description/recommended/icon → 走 ac-ask v2 新卡（Claude 风格）；
       否则保持 ac-choice 旧版式（向后兼容存量卡片）。 */
    AgentChatApp.prototype._isChoiceV2 = function (meta) {
        if (!meta || !Array.isArray(meta.questions)) return false;
        for (var i = 0; i < meta.questions.length; i++) {
            var q = meta.questions[i] || {};
            if (q.category || q.allow_attach || q.custom_multiline) return true;
            var opts = Array.isArray(q.options) ? q.options : [];
            for (var j = 0; j < opts.length; j++) {
                var o = opts[j] || {};
                if (o.description || o.desc || o.recommended || o.icon) return true;
            }
        }
        return false;
    };

    AgentChatApp.prototype.appendChoiceCard = function (meta, opts) {
        opts = opts || {};
        const self = this;
        if (!meta || !meta.question_id || !Array.isArray(meta.questions)) return null;
        // v2 schema 走 ac-ask 新卡（Claude 风格 Tab+Radio 大卡+附件+聊聊）
        if (self._isChoiceV2(meta)) {
            return self.appendAskCardV2(meta, opts);
        }
        // 去重：同 question_id 已渲染则更新态不重画
        if (self.$col.querySelector('.ac-choice[data-question-id="' + meta.question_id + '"]')) return null;

        const card = el('div', 'ac-choice');
        card.dataset.questionId = meta.question_id;
        // R344 实机修复：timeout_resolved 也是终态——服务端已按最优解执行，
        // 必须渲染「已超时自动处理」而非「待回答」，否则用户提交被服务端拒答
        // （非 pending 拒答门）造成「点了没反应」死路。
        const isTimeoutResolved = meta.status === 'timeout_resolved';
        const answered = meta.status === 'answered' || isTimeoutResolved;

        const head = el('div', 'ac-choice-head');
        var askerRaw = (meta.asker && (meta.asker.role_name || meta.asker.role_code)) || '智能体';
        var askerBtn = el('button', 'ac-choice-asker ac-choice-asker-link', self.humanizeChoiceRoleName(askerRaw));
        askerBtn.type = 'button';
        askerBtn.title = '角色：' + askerRaw + '\n点击查看该角色/智能体';
        askerBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            window.location.href = '/agent/frontend/team?view=roles';
        });
        head.appendChild(askerBtn);
        head.appendChild(document.createTextNode('请你确认'));
        const badge = el('span', 'ac-choice-state', isTimeoutResolved ? '已超时·按最优解自动处理 ⏱' : (answered ? '已回答 ✓' : '待回答'));
        if (answered) badge.classList.add('is-done');
        head.appendChild(badge);
        card.appendChild(head);

        const single = meta.questions.length === 1;
        meta.questions.forEach(function (q, qi) {
            const qb = el('div', 'ac-choice-q');
            qb.dataset.qkey = q.key || ('q' + (qi + 1));
            const qtitle = el('div', 'ac-choice-qtext');
            qtitle.appendChild(document.createTextNode((qi + 1) + '. '));
            self.appendHumanizedChoiceText(qtitle, q.question || '');
            qb.appendChild(qtitle);
            const optsRow = el('div', 'ac-choice-opts');
            (q.options || []).forEach(function (o) {
                const b = el('button', 'ac-choice-opt', self.humanizeChoiceQuestionText(o.label || o.value));
                b.type = 'button';
                b.dataset.value = o.value || o.label || '';
                if (o.hint) b.title = o.hint;
                if (answered) {
                    b.disabled = true;
                    const ans = meta.answers ? meta.answers[qb.dataset.qkey] : null;
                    if (ans && String(ans) === b.dataset.value) b.classList.add('is-picked');
                } else {
                    b.addEventListener('click', function () {
                        if (card.dataset.submitting === '1') return;
                        if (single) {
                            // 单题卡：一键即答
                            self.submitChoiceAnswer(card, meta, { forced: { key: qb.dataset.qkey, value: b.dataset.value, label: o.label || o.value } });
                        } else {
                            // 多题卡：切换选中（同题单选）
                            const was = b.classList.contains('is-picked');
                            optsRow.querySelectorAll('.ac-choice-opt').forEach(function (x) { x.classList.remove('is-picked'); });
                            if (!was) b.classList.add('is-picked');
                        }
                    });
                }
                optsRow.appendChild(b);
            });
            if ((q.options || []).length) qb.appendChild(optsRow);
            if (q.allow_custom !== false) {
                const custom = el('input', 'ac-choice-custom');
                custom.type = 'text';
                custom.placeholder = answered ? '' : '或自由填写…';
                custom.dataset.qkey = qb.dataset.qkey;
                if (answered) {
                    custom.disabled = true;
                    const ans = meta.answers ? meta.answers[qb.dataset.qkey] : null;
                    const isOpt = (q.options || []).some(function (o) { return String(o.value || o.label) === String(ans); });
                    if (ans && !isOpt) custom.value = String(ans);
                }
                qb.appendChild(custom);
            }
            card.appendChild(qb);
        });

        if (!answered && !single) {
            const foot = el('div', 'ac-choice-foot');
            const submitBtn = el('button', 'ac-choice-submit', '提交回答');
            submitBtn.type = 'button';
            submitBtn.addEventListener('click', function () {
                if (card.dataset.submitting === '1') return;
                self.submitChoiceAnswer(card, meta, {});
            });
            foot.appendChild(submitBtn);
            card.appendChild(foot);
        }
        if (answered && meta.answer_text) {
            card.appendChild(el('div', 'ac-choice-answered-text', '你的回答：' + self.humanizeChoiceQuestionText(meta.answer_text).replace(/\[DLV:\d+\]/g, '该交付物')));
        }
        if (!answered) {
            const err = el('div', 'ac-choice-err');
            err.style.display = 'none';
            card.appendChild(err);
        }

        // 插入位置：默认列尾
        this.$col.appendChild(card);
        this.scrollBottom();
        return card;
    };

    /* 巡检汇报卡（2026-12-05 流程韧性）：牵头人/管理层巡检汇报醒目呈现——
       普通 system 气泡的失败死讯无任何视觉权重，混在协作回流里等于没报。
       meta.kind=team_report；正文剥掉「【团队巡检汇报·xx】（scope ref）」前缀只留报告本体。 */
    AgentChatApp.prototype.appendTeamReportCard = function (meta, opts) {
        opts = opts || {};
        const self = this;
        if (!meta || meta.kind !== 'team_report') return null;
        const mid = parseInt(opts.messageId || 0, 10) || 0;
        // 去重：同 message_id 已渲染不重画（轮询/流式/历史三通道汇合）
        if (mid > 0 && self.$col.querySelector('.ac-report[data-message-id="' + mid + '"]')) return null;

        const card = el('div', 'ac-report');
        if (mid > 0) card.dataset.messageId = String(mid);

        const head = el('div', 'ac-report-head');
        head.appendChild(el('span', 'ac-report-icon', '⚠'));
        const roleId = parseInt(meta.role_id || 0, 10) || 0;
        const roleName = String(meta.role_name || '') || (roleId > 0 ? self.roleNameOf(roleId) : '') || '智能体';
        head.appendChild(document.createTextNode(self.humanizeChoiceRoleName(roleName) + ' · 巡检汇报'));
        const scopeLabels = { flow: '流程巡检', node: '节点巡检', role: '角色巡检' };
        const scopeTxt = scopeLabels[String(meta.patrol_scope || '')] || ('巡检 ' + String(meta.patrol_scope || ''));
        head.appendChild(el('span', 'ac-report-scope', scopeTxt));
        card.appendChild(head);

        // 正文：剥掉落库时的「【团队巡检汇报·xx】（scope ref）\n」前缀，只留报告本体
        let body = String(opts.content || '');
        body = body.replace(/^【团队巡检汇报·[^】]*】（[^）]*）\s*\n?/, '');
        card.appendChild(el('div', 'ac-report-body', body));

        const flowId = parseInt(meta.flow_id || 0, 10) || 0;
        if (flowId > 0) {
            const ops = el('div', 'ac-report-ops');
            const link = el('a', 'ac-report-link', '查看流程 →');
            link.href = '/agent/frontend/flow?flow_id=' + flowId;
            link.title = '打开流程编排页查看该流程的运行与节点';
            ops.appendChild(link);
            card.appendChild(ops);
        }

        this.$col.appendChild(card);
        this.scrollBottom();
        return card;
    };

    /* 汇报唤回（轻量版审批唤回）：提示音复用审批双音（共享节流）+桌面通知（仅后台）。
       报告是通报非待办——不做标题闪烁，用户不回应也无需停闪逻辑。 */
    AgentChatApp.prototype.reportAttentionPing = function (meta, bodyText) {
        const self = this;
        try {
            if (!this._apprBeepAt || Date.now() - this._apprBeepAt > 3000) {
                this._apprBeepAt = Date.now();
                const AC = window.AudioContext || window.webkitAudioContext;
                if (AC) {
                    const ac = this._apprAC || (this._apprAC = new AC());
                    if (ac.state === 'suspended') ac.resume();
                    [880, 660].forEach(function (freq, i) {
                        const osc = ac.createOscillator(), g = ac.createGain();
                        osc.type = 'triangle'; osc.frequency.value = freq;
                        const t0 = ac.currentTime + i * 0.18;
                        g.gain.setValueAtTime(0.0001, t0);
                        g.gain.exponentialRampToValueAtTime(0.05, t0 + 0.02);
                        g.gain.exponentialRampToValueAtTime(0.0001, t0 + 0.16);
                        osc.connect(g); g.connect(ac.destination);
                        osc.start(t0); osc.stop(t0 + 0.18);
                    });
                }
            }
        } catch (eAudio) {}
        if (!document.hidden || !window.Notification) return;
        const roleName = String(meta.role_name || '') || '智能体';
        const fire = function () {
            try {
                const n = new Notification('巡检汇报 · ' + roleName, {
                    body: String(bodyText || '').split('\n')[0].slice(0, 120),
                    tag: 'agent-report-' + (meta._messageId || Date.now())
                });
                n.onclick = function () { window.focus(); n.close(); };
            } catch (eN) {}
        };
        if (Notification.permission === 'granted') fire();
        else if (Notification.permission === 'default') {
            Notification.requestPermission().then(function (r) { if (r === 'granted') fire(); });
        }
    };

    /* 收集答案 → POST /chat/answer → 卡片结算 + 拉取新消息（用户答案行/助手回复经轮询同口径渲染，零重复） */
    AgentChatApp.prototype.submitChoiceAnswer = function (card, meta, opt) {
        const self = this;
        const forced = opt.forced || null;
        const answers = {};
        const parts = [];
        let missing = null;
        meta.questions.forEach(function (q, qi) {
            const key = q.key || ('q' + (qi + 1));
            let val = '';
            if (forced && forced.key === key) {
                val = forced.value;
            } else {
                const qb = card.querySelector('.ac-choice-q[data-qkey="' + key + '"]');
                if (qb) {
                    const custom = qb.querySelector('.ac-choice-custom');
                    const customText = custom && custom.value ? custom.value.trim() : '';
                    const picked = qb.querySelector('.ac-choice-opt.is-picked');
                    if (customText !== '') {
                        val = customText;
                    } else if (picked) {
                        val = picked.dataset.value || picked.textContent;
                    }
                }
            }
            if (val !== '') {
                answers[key] = val;
                // 展示文本用「题文：答案」，题文截断防过长
                let qt = String(q.question || key);
                if (qt.length > 40) qt = qt.slice(0, 40) + '…';
                parts.push(qt + '：' + val);
            } else if (q.required !== false && !missing) {
                missing = q;
            }
        });
        const errBox = card.querySelector('.ac-choice-err');
        if (missing && !forced) {
            if (errBox) {
                errBox.textContent = '还有必答题未回答：' + (missing.question || missing.key);
                errBox.style.display = '';
            }
            return;
        }
        if (!Object.keys(answers).length) {
            if (errBox) {
                errBox.textContent = '请先选择或填写答案';
                errBox.style.display = '';
            }
            return;
        }
        const displayText = parts.join('；');
        card.dataset.submitting = '1';
        card.querySelectorAll('button, input').forEach(function (x) { x.disabled = true; });
        const head = card.querySelector('.ac-choice-state');
        if (head) head.textContent = '提交中…';

        apiPost(this.apiBase + '/answer', {
            session_id: this.sessionId,
            question_id: meta.question_id,
            answers: answers,
            display_text: displayText
        }).then(function (res) {
            if (!(res && res.success)) {
                card.dataset.submitting = '';
                card.querySelectorAll('button, input').forEach(function (x) { x.disabled = false; });
                if (errBox) {
                    errBox.textContent = '提交失败：' + ((res && res.msg) || '网络错误');
                    errBox.style.display = '';
                }
                if (head) head.textContent = '待回答';
                return;
            }
            const routed = res.data && res.data.routed ? res.data.routed : '';
            if (routed === 'turn') {
                // BUG-284 流式化：交互答案走 runtime_task 流式回合（与普通发送同构）——
                // 修复前服务端同步 runTurn 全回合阻塞 4-9s+，卡片冻结「提交中…」零渐进反馈。
                // 服务端已验证+markAnswered+下发 answer_meta，此处立即结算卡片+用户气泡回显，
                // 助手回复经 SSE chunk 渐进渲染（去重：sending 闸死 poll + finishTurn 不重载历史）。
                // BUG-287d：busy 排队——回合进行中提交答案不得并行起跑
                // （服务端并发护栏拒绝第二回合时 catch 复位会误清第一回合 UI 状态，
                //  轮询闸提前打开=重复气泡）；但答案已服务端落库 markAnswered，
                // 简单拒绝=答案永不得响应。排队语义：卡片按已答结算+入队，
                // finishTurn 终态自动接续起跑——答案必然得到响应，且零并行腐败。
                if (self.sending) {
                    self.settleChoiceCard(card, meta, answers, displayText);
                    self.appendMessage('user', displayText);
                    self.scrollBottom(true);
                    const queuedMeta = (res.data && res.data.answer_meta) || null;
                    self._queuedChoiceTurns = self._queuedChoiceTurns || [];
                    self._queuedChoiceTurns.push({
                        text: displayText,
                        extra: queuedMeta ? { meta_json_extra: queuedMeta } : null
                    });
                    notify('答案已记录，当前回合结束后自动继续');
                    return;
                }
                self.settleChoiceCard(card, meta, answers, displayText);
                self.appendMessage('user', displayText);
                self.scrollBottom(true);
                self.sending = true;
                self.$send.disabled = true;
                self.$stop.classList.add('show');
                const answerMeta = (res.data && res.data.answer_meta) || null;
                self.startChatTurn(displayText, null, null, answerMeta ? { meta_json_extra: answerMeta } : null)
                    .catch(function (err) {
                        self.sending = false;
                        self.$stop.classList.remove('show');
                        self.updateSendState();
                        self.appendMessage('assistant', '发送失败：' + (err && err.message ? err.message : String(err)) + (err && err.details ? ' · ' + err.details : ''));
                    });
                return;
            }
            // reply_to 异步派单路径：服务端已完成派单+系统确认行，本地结算+补拉
            self.settleChoiceCard(card, meta, answers, displayText);
            // 用户答案行/助手回复/系统确认行经历史轮询口径即时补拉（幂等去重）
            setTimeout(function () { self.pollNewMessages(); }, 600);
        }).catch(function () {
            card.dataset.submitting = '';
            card.querySelectorAll('button, input').forEach(function (x) { x.disabled = false; });
            if (errBox) {
                errBox.textContent = '提交失败：网络错误';
                errBox.style.display = '';
            }
            if (head) head.textContent = '待回答';
        });
    };

    /* 本地结算卡片为已答态（服务端 meta 已落库，重开/轮询历史即已答渲染） */
    AgentChatApp.prototype.settleChoiceCard = function (card, meta, answers, displayText) {
        meta.status = 'answered';
        meta.answers = answers;
        card.dataset.submitting = '';
        card.querySelectorAll('button, input').forEach(function (x) { x.disabled = true; });
        // 高亮命中选项
        meta.questions.forEach(function (q, qi) {
            const key = q.key || ('q' + (qi + 1));
            const ans = answers[key];
            if (!ans) return;
            const qb = card.querySelector('.ac-choice-q[data-qkey="' + key + '"]');
            if (!qb) return;
            qb.querySelectorAll('.ac-choice-opt').forEach(function (x) {
                if (String(x.dataset.value) === String(ans)) x.classList.add('is-picked');
            });
            const custom = qb.querySelector('.ac-choice-custom');
            if (custom) {
                const isOpt = Array.prototype.some.call(qb.querySelectorAll('.ac-choice-opt'), function (x) {
                    return String(x.dataset.value) === String(ans);
                });
                if (!isOpt) custom.value = String(ans);
            }
        });
        const head = card.querySelector('.ac-choice-state');
        if (head) { head.textContent = '已回答 ✓'; head.classList.add('is-done'); }
        const foot = card.querySelector('.ac-choice-foot');
        if (foot) foot.remove();
        const err = card.querySelector('.ac-choice-err');
        if (err) err.remove();
        card.appendChild(el('div', 'ac-choice-answered-text', '你的回答：' + displayText));
    };

    /* ================== ac-ask v2：Claude 风格选择问题卡 ==================
       schema 升级（向后兼容）：q.category / q.allow_attach / q.custom_multiline
       o.description / o.recommended / o.icon
       布局：Tab 分组（多题时）+ 页码 + Radio 大卡片 + 多行自定义输入 + 附件 +
             底部 [提交 ⌘↵] [💬 和智能体聊聊] [下一题 →] */
    AgentChatApp.prototype.appendAskCardV2 = function (meta, opts) {
        opts = opts || {};
        const self = this;
        if (self.$col.querySelector('.ac-ask[data-question-id="' + meta.question_id + '"]')) return null;
        // R344 实机修复：timeout_resolved 终态同 answered 处理——服务端已按
        // 最优解自动执行，渲染「已超时自动处理」+ 禁交互，而非假「待回答」。
        const isTimeoutResolved = meta.status === 'timeout_resolved';
        const answered = meta.status === 'answered' || isTimeoutResolved;
        const questions = meta.questions;
        const single = questions.length === 1;

        const card = el('div', 'ac-ask');
        card.dataset.questionId = meta.question_id;
        card.dataset.currentTab = '0';

        // ----- 头部：图标 + 提问者 + 「需要你的输入」 + 页码 + 状态徽标 -----
        const head = el('div', 'ac-ask-head');
        head.appendChild(el('span', 'ac-ask-icon', '?'));
        var askerRaw = (meta.asker && (meta.asker.role_name || meta.asker.role_code)) || '智能体';
        var askerBtn = el('button', 'ac-ask-asker', self.humanizeChoiceRoleName(askerRaw));
        askerBtn.type = 'button';
        askerBtn.title = '角色：' + askerRaw;
        askerBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            window.location.href = '/agent/frontend/team?view=roles';
        });
        head.appendChild(askerBtn);
        head.appendChild(el('span', 'ac-ask-title-text', '需要你的输入'));
        const pageInd = el('span', 'ac-ask-page', '1 / ' + questions.length);
        head.appendChild(pageInd);
        const badge = el('span', 'ac-ask-state', isTimeoutResolved ? '已超时·按最优解自动处理 ⏱' : (answered ? '已回答 ✓' : '待回答'));
        if (answered) badge.classList.add('is-done');
        head.appendChild(badge);
        card.appendChild(head);

        // ----- Tab 行（多题才显示） -----
        var tabRow = null;
        if (!single) {
            tabRow = el('div', 'ac-ask-tabs');
            questions.forEach(function (q, qi) {
                const tabName = q.category || q.key || ('问题' + (qi + 1));
                const tab = el('button', 'ac-ask-tab' + (qi === 0 ? ' is-active' : ''), tabName);
                tab.type = 'button';
                tab.dataset.tabIndex = String(qi);
                tab.addEventListener('click', function () {
                    if (card.dataset.submitting === '1') return;
                    self._askSwitchTab(card, meta, qi);
                });
                tabRow.appendChild(tab);
            });
            card.appendChild(tabRow);
        }

        // ----- 题面板容器：每次只渲染当前 tab -----
        const bodyWrap = el('div', 'ac-ask-body');
        card.appendChild(bodyWrap);

        // 错误条
        const errBox = el('div', 'ac-ask-err');
        errBox.style.display = 'none';
        card.appendChild(errBox);

        // ----- 底部三按钮 -----
        const foot = el('div', 'ac-ask-foot');
        const submitBtn = el('button', 'ac-ask-submit');
        submitBtn.type = 'button';
        submitBtn.innerHTML = '提交 <kbd>⌘↵</kbd>';
        submitBtn.addEventListener('click', function () {
            if (card.dataset.submitting === '1') return;
            self.submitAskV2(card, meta, {});
        });
        foot.appendChild(submitBtn);

        const chatBtn = el('button', 'ac-ask-chat', '💬 和智能体聊聊');
        chatBtn.type = 'button';
        chatBtn.title = '暂不答题，把当前问题作为引用注入输入框自由讨论';
        chatBtn.addEventListener('click', function () {
            self._askChatAbout(card, meta);
        });
        foot.appendChild(chatBtn);

        var nextBtn = null;
        if (!single) {
            nextBtn = el('button', 'ac-ask-next', '下一题 →');
            nextBtn.type = 'button';
            nextBtn.addEventListener('click', function () {
                const cur = parseInt(card.dataset.currentTab || '0', 10);
                const nxt = (cur + 1) % questions.length;
                self._askSwitchTab(card, meta, nxt);
            });
            foot.appendChild(nextBtn);
        }
        if (!answered) card.appendChild(foot);

        // ----- 已答摘要 -----
        if (answered && meta.answer_text) {
            const summary = el('div', 'ac-ask-answered', '你的回答：' + self.humanizeChoiceQuestionText(meta.answer_text).replace(/\[DLV:\d+\]/g, '该交付物'));
            card.appendChild(summary);
        }

        // 初始渲染第 0 题
        self._askRenderQuestion(card, meta, 0, bodyWrap);
        self._askRefreshState(card, meta);

        // ----- 全局 Cmd+Enter 快捷键（仅当本卡是焦点/最新一张时） -----
        if (!answered) {
            const keyHandler = function (e) {
                if ((e.metaKey || e.ctrlKey) && e.key === 'Enter') {
                    if (!document.body.contains(card)) {
                        document.removeEventListener('keydown', keyHandler);
                        return;
                    }
                    // 仅当焦点在本卡内、或本卡是最新的未答卡
                    if (card.contains(document.activeElement) || card.dataset.submitting !== '1') {
                        e.preventDefault();
                        self.submitAskV2(card, meta, {});
                    }
                }
            };
            document.addEventListener('keydown', keyHandler);
        }

        this.$col.appendChild(card);
        this.scrollBottom();
        return card;
    };

    /* 切 Tab 重渲染当前题 */
    AgentChatApp.prototype._askSwitchTab = function (card, meta, index) {
        card.dataset.currentTab = String(index);
        // tab 高亮
        card.querySelectorAll('.ac-ask-tab').forEach(function (t) {
            const ti = parseInt(t.dataset.tabIndex || '-1', 10);
            if (ti === index) t.classList.add('is-active');
            else t.classList.remove('is-active');
        });
        // 页码
        const pageInd = card.querySelector('.ac-ask-page');
        if (pageInd) pageInd.textContent = (index + 1) + ' / ' + meta.questions.length;
        // 重渲染题面板
        const body = card.querySelector('.ac-ask-body');
        if (body) {
            body.innerHTML = '';
            this._askRenderQuestion(card, meta, index, body);
        }
        this._askRefreshState(card, meta);
    };

    /* 渲染一题：题干 + Radio 大卡片 + 自定义输入 + 附件 */
    AgentChatApp.prototype._askRenderQuestion = function (card, meta, index, container) {
        const self = this;
        const q = meta.questions[index];
        if (!q) return;
        const qkey = q.key || ('q' + (index + 1));
        // R344 实机修复：timeout_resolved 终态同样禁交互（否则按钮可点无响应=死路）
        const answered = meta.status === 'answered' || meta.status === 'timeout_resolved';
        // 未答时优先用暂存答案（Tab 切换重渲染恢复）；已答时用 meta.answers
        const storedAns = (card._askAnswers || {})[qkey];
        const ans = answered
            ? (meta.answers ? meta.answers[qkey] : null)
            : (storedAns !== undefined ? storedAns : null);

        // 题干
        const qtext = el('div', 'ac-ask-qtext');
        self.appendHumanizedChoiceText(qtext, q.question || '');
        container.appendChild(qtext);

        // Radio 大卡片选项
        const optsWrap = el('div', 'ac-ask-opts');
        (q.options || []).forEach(function (o) {
            const optBtn = el('button', 'ac-ask-opt');
            optBtn.type = 'button';
            optBtn.dataset.value = o.value || o.label || '';
            optBtn.dataset.qkey = qkey;
            if (answered) optBtn.disabled = true;
            if (ans && String(ans) === optBtn.dataset.value) optBtn.classList.add('is-picked');

            // Radio 圆点
            optBtn.appendChild(el('span', 'ac-ask-radio'));

            // 图标（可选）
            if (o.icon) {
                optBtn.appendChild(el('span', 'ac-ask-opt-icon', o.icon));
            }

            // 主区：label + 推荐标记 + 描述
            const main = el('div', 'ac-ask-opt-main');
            const labelLine = el('div', 'ac-ask-opt-label');
            self.appendHumanizedChoiceText(labelLine, o.label || o.value || '');
            if (o.recommended) {
                labelLine.appendChild(el('span', 'ac-ask-opt-rec', '（推荐）'));
            }
            main.appendChild(labelLine);
            const desc = o.description || o.desc || '';
            if (desc) {
                main.appendChild(el('div', 'ac-ask-opt-desc', desc));
            }
            optBtn.appendChild(main);

            if (!answered) {
                optBtn.addEventListener('click', function () {
                    if (card.dataset.submitting === '1') return;
                    // 单题卡一键提交
                    if (meta.questions.length === 1 && !q.allow_custom) {
                        self.submitAskV2(card, meta, { forced: { key: qkey, value: optBtn.dataset.value, label: o.label || o.value } });
                        return;
                    }
                    // 多题卡或带自定义：切换选中
                    const wasPicked = optBtn.classList.contains('is-picked');
                    optsWrap.querySelectorAll('.ac-ask-opt').forEach(function (x) { x.classList.remove('is-picked'); });
                    if (!wasPicked) optBtn.classList.add('is-picked');
                    // 暂存到 card._askAnswers（Tab 切换重渲染后仍能恢复）
                    if (!card._askAnswers) card._askAnswers = {};
                    if (!wasPicked) {
                        card._askAnswers[qkey] = optBtn.dataset.value || optBtn.textContent;
                    } else {
                        delete card._askAnswers[qkey];
                    }
                    self._askRefreshState(card, meta);
                });
            }
            optsWrap.appendChild(optBtn);
        });
        if ((q.options || []).length) container.appendChild(optsWrap);

        // 自定义输入 + 附件
        if (q.allow_custom !== false) {
            const customWrap = el('div', 'ac-ask-custom-wrap');
            const customLabelRow = el('div', 'ac-ask-custom-label');
            customLabelRow.appendChild(el('span', null, '或输入自定义回复：'));
            // 附件按钮（可选）
            if (q.allow_attach) {
                const attachBtn = el('button', 'ac-ask-attach-btn', '📎 添加图片');
                attachBtn.type = 'button';
                attachBtn.dataset.qkey = qkey;
                if (answered) attachBtn.disabled = true;
                attachBtn.addEventListener('click', function () {
                    self._askPickImage(card, meta, qkey);
                });
                customLabelRow.appendChild(attachBtn);
            }
            customWrap.appendChild(customLabelRow);

            const isMultiline = !!q.custom_multiline;
            const customInput = isMultiline
                ? el('textarea', 'ac-ask-custom')
                : el('input', 'ac-ask-custom');
            if (isMultiline) customInput.dataset.multiline = '1';
            else customInput.type = 'text';
            customInput.placeholder = answered ? '' : '输入你的回答…';
            customInput.dataset.qkey = qkey;
            if (answered) {
                customInput.disabled = true;
                // 已答：答案回填
                if (ans) {
                    const isOpt = (q.options || []).some(function (o) { return String(o.value || o.label) === String(ans); });
                    if (!isOpt) customInput.value = String(ans);
                }
            } else {
                // 未答：恢复暂存答案（若该值不是某个选项 value）
                if (ans) {
                    const isOpt = (q.options || []).some(function (o) { return String(o.value || o.label) === String(ans); });
                    if (!isOpt) customInput.value = String(ans);
                }
                customInput.addEventListener('input', function () {
                    if (!card._askAnswers) card._askAnswers = {};
                    const v = customInput.value.trim();
                    if (v !== '') card._askAnswers[qkey] = v;
                    else delete card._askAnswers[qkey];
                    self._askRefreshState(card, meta);
                });
            }
            customWrap.appendChild(customInput);

            // 附件 strip（容器，图片添加后填充）
            if (q.allow_attach) {
                const strip = el('div', 'ac-ask-attach-strip');
                strip.dataset.qkey = qkey;
                strip.style.display = 'none';
                customWrap.appendChild(strip);
            }
            container.appendChild(customWrap);
        }
    };

    /* 校验答案完整度并刷新提交按钮状态 */
    AgentChatApp.prototype._askRefreshState = function (card, meta) {
        const submitBtn = card.querySelector('.ac-ask-submit');
        if (!submitBtn) return;
        const answered = meta.status === 'answered' || meta.status === 'timeout_resolved';
        if (answered) {
            submitBtn.disabled = true;
            // 已答卡：所有 Tab 全标 done
            card.querySelectorAll('.ac-ask-tab').forEach(function (t) { t.classList.add('is-done'); });
            return;
        }
        const missing = [];
        meta.questions.forEach(function (q, qi) {
            if (q.required === false) return;
            const qkey = q.key || ('q' + (qi + 1));
            // 检查 card 内当前所有 qkey 的 dom： picked / custom
            // 注意：因 Tab 切换只渲染当前题，所以已答状态需要存到 card.dataset 或读取 answers 暂存
            const stored = (card._askAnswers || {})[qkey];
            if (stored && String(stored).trim() !== '') return;
            // 当前题的实时 dom 检查
            const picked = card.querySelector('.ac-ask-opt.is-picked[data-qkey="' + qkey + '"]');
            const customInput = card.querySelector('.ac-ask-custom[data-qkey="' + qkey + '"]');
            const customVal = customInput && customInput.value ? customInput.value.trim() : '';
            if (picked || customVal !== '') return;
            missing.push(q.question || qkey);
        });
        if (missing.length) {
            submitBtn.disabled = true;
            submitBtn.title = '还有必答题未回答：' + missing[0];
        } else {
            submitBtn.disabled = false;
            submitBtn.title = '';
        }
        // Tab is-done 标记：该题已有暂存答案或当前 dom 已选/已填
        meta.questions.forEach(function (q, qi) {
            const qkey = q.key || ('q' + (qi + 1));
            const tabEl = card.querySelector('.ac-ask-tab[data-tab-index="' + qi + '"]');
            if (!tabEl) return;
            const stored = (card._askAnswers || {})[qkey];
            const picked = card.querySelector('.ac-ask-opt.is-picked[data-qkey="' + qkey + '"]');
            const customInput = card.querySelector('.ac-ask-custom[data-qkey="' + qkey + '"]');
            const customVal = customInput && customInput.value ? customInput.value.trim() : '';
            const hasAnswer = (stored && String(stored).trim() !== '') || !!picked || customVal !== '';
            if (hasAnswer) tabEl.classList.add('is-done');
            else tabEl.classList.remove('is-done');
        });
    };

    /* 把当前选项/输入暂存进 card._askAnswers，再校验并 POST /chat/answer */
    AgentChatApp.prototype.submitAskV2 = function (card, meta, opt) {
        const self = this;
        const forced = opt.forced || null;
        // 先把当前 tab 的选项/输入存入暂存
        if (!card._askAnswers) card._askAnswers = {};
        const curQkey = (function () {
            const idx = parseInt(card.dataset.currentTab || '0', 10);
            const q = meta.questions[idx];
            return q ? (q.key || ('q' + (idx + 1))) : null;
        })();
        if (curQkey) {
            const picked = card.querySelector('.ac-ask-opt.is-picked[data-qkey="' + curQkey + '"]');
            const customInput = card.querySelector('.ac-ask-custom[data-qkey="' + curQkey + '"]');
            const customVal = customInput && customInput.value ? customInput.value.trim() : '';
            if (customVal !== '') card._askAnswers[curQkey] = customVal;
            else if (picked) card._askAnswers[curQkey] = picked.dataset.value || picked.textContent;
        }
        // forced 覆盖（单题一键答）
        if (forced) card._askAnswers[forced.key] = forced.value;

        // 汇总答案
        const answers = {};
        const parts = [];
        let firstMissing = null;
        meta.questions.forEach(function (q, qi) {
            const key = q.key || ('q' + (qi + 1));
            const val = card._askAnswers[key];
            if (val && String(val).trim() !== '') {
                answers[key] = val;
                let qt = String(q.question || key);
                if (qt.length > 40) qt = qt.slice(0, 40) + '…';
                parts.push(qt + '：' + val);
            } else if (q.required !== false && !firstMissing) {
                firstMissing = q;
            }
        });
        const errBox = card.querySelector('.ac-ask-err');
        if (firstMissing && !forced) {
            if (errBox) {
                errBox.textContent = '还有必答题未回答：' + (firstMissing.question || firstMissing.key);
                errBox.style.display = '';
            }
            return;
        }
        if (!Object.keys(answers).length) {
            if (errBox) {
                errBox.textContent = '请先选择或填写答案';
                errBox.style.display = '';
            }
            return;
        }
        const displayText = parts.join('；');
        card.dataset.submitting = '1';
        card.querySelectorAll('button, input, textarea').forEach(function (x) { x.disabled = true; });
        const head = card.querySelector('.ac-ask-state');
        if (head) head.textContent = '提交中…';

        // 收集附件（如果 q.allow_attach 启用且本卡有图）
        const images = [];
        if (card._askImages) {
            Object.keys(card._askImages).forEach(function (k) {
                (card._askImages[k] || []).forEach(function (img) {
                    images.push(img);
                });
            });
        }

        // 乐观结算：后端在跑 LLM 回合前已 markAnswered 落库，回合可能耗几十秒——
        // 前端不等响应，先把卡片切到已答态；失败仅在 console 留痕（用户消息已进库）
        self.settleAskV2(card, meta, answers, displayText);
        setTimeout(function () { self.pollNewMessages(); }, 1200);
        apiPost(this.apiBase + '/answer', {
            session_id: this.sessionId,
            question_id: meta.question_id,
            answers: answers,
            display_text: displayText,
            images: images.length ? images : undefined
        }).then(function (res) {
            if (!(res && res.success)) {
                console.warn('[ac-ask] answer endpoint non-success', res);
            }
            setTimeout(function () { self.pollNewMessages(); }, 600);
        }).catch(function (e) {
            console.warn('[ac-ask] answer endpoint error', e);
        });
    };

    /* 结算卡片为已答态 */
    AgentChatApp.prototype.settleAskV2 = function (card, meta, answers, displayText) {
        meta.status = 'answered';
        meta.answers = answers;
        card.dataset.submitting = '';
        card.querySelectorAll('button, input, textarea').forEach(function (x) { x.disabled = true; });
        // tab 全标 ✓
        card.querySelectorAll('.ac-ask-tab').forEach(function (t) { t.classList.add('is-done'); });
        const head = card.querySelector('.ac-ask-state');
        if (head) { head.textContent = '已回答 ✓'; head.classList.add('is-done'); }
        // 底部按钮行撤掉
        const foot = card.querySelector('.ac-ask-foot');
        if (foot) foot.remove();
        const errBox = card.querySelector('.ac-ask-err');
        if (errBox) errBox.remove();
        // 已答摘要
        card.appendChild(el('div', 'ac-ask-answered', '你的回答：' + displayText));
    };

    /* 「和智能体聊聊」：把当前问题作为引用注入输入框 */
    AgentChatApp.prototype._askChatAbout = function (card, meta) {
        const idx = parseInt(card.dataset.currentTab || '0', 10);
        const q = meta.questions[idx] || meta.questions[0];
        if (!q || !this.$input) return;
        const asker = (meta.asker && (meta.asker.role_name || meta.asker.role_code)) || '智能体';
        const quote = '关于' + asker + '的提问「' + (q.question || '') + '」——';
        const curVal = this.$input.value || '';
        this.$input.value = quote + (curVal ? '\n' + curVal : '');
        this.$input.focus();
        // 视觉反馈：卡片短暂高亮闪烁
        card.style.transition = 'box-shadow .3s';
        card.style.boxShadow = '0 0 0 3px var(--ac-accent-soft)';
        setTimeout(function () { card.style.boxShadow = ''; }, 600);
    };

    /* 图片附件：选择本地图片 → base64 存到 card._askImages[qkey] */
    AgentChatApp.prototype._askPickImage = function (card, meta, qkey) {
        const self = this;
        const input = document.createElement('input');
        input.type = 'file';
        input.accept = 'image/*';
        input.multiple = true;
        input.addEventListener('change', function () {
            if (!input.files || !input.files.length) return;
            if (!card._askImages) card._askImages = {};
            if (!card._askImages[qkey]) card._askImages[qkey] = [];
            Array.prototype.forEach.call(input.files, function (file) {
                const reader = new FileReader();
                reader.onload = function (e) {
                    const dataUrl = e.target && e.target.result ? String(e.target.result) : '';
                    if (!dataUrl) return;
                    card._askImages[qkey].push({ name: file.name || 'image', url: dataUrl });
                    self._askRenderAttachStrip(card, qkey);
                };
                reader.readAsDataURL(file);
            });
        });
        input.click();
    };

    /* 渲染附件缩略图 */
    AgentChatApp.prototype._askRenderAttachStrip = function (card, qkey) {
        const strip = card.querySelector('.ac-ask-attach-strip[data-qkey="' + qkey + '"]');
        if (!strip) return;
        const images = (card._askImages && card._askImages[qkey]) || [];
        strip.innerHTML = '';
        if (!images.length) {
            strip.style.display = 'none';
            return;
        }
        strip.style.display = 'flex';
        images.forEach(function (img, i) {
            const chip = el('div', 'ac-ask-attach-chip');
            const im = document.createElement('img');
            im.src = img.url;
            im.alt = img.name || '';
            chip.appendChild(im);
            const xBtn = el('button', 'ac-ask-attach-x', '×');
            xBtn.type = 'button';
            xBtn.addEventListener('click', function () {
                images.splice(i, 1);
                card._askImages[qkey] = images;
                // 重渲染
                const ev = new Event('click');
                strip.innerHTML = '';
                // 直接重画
                const self2 = null; // 简化：直接递归
                const strips = card.querySelectorAll('.ac-ask-attach-strip[data-qkey="' + qkey + '"]');
                strips.forEach(function (s) {
                    s.innerHTML = '';
                    if (!images.length) {
                        s.style.display = 'none';
                        return;
                    }
                    s.style.display = 'flex';
                    images.forEach(function (img2) {
                        const chip2 = el('div', 'ac-ask-attach-chip');
                        const im2 = document.createElement('img');
                        im2.src = img2.url;
                        chip2.appendChild(im2);
                        s.appendChild(chip2);
                    });
                });
            });
            chip.appendChild(xBtn);
            strip.appendChild(chip);
        });
    };

    /* ---------- 思考过程块（thinking 事件流式累积） ---------- */

    AgentChatApp.prototype.ensureThinkBlock = function () {
        if (this.activeThink) return;
        // details/summary 原生折叠：流式期间展开（实时可见推理进展），
        // 回合结束 finishTurn 自动收起——思维链是过程证据不是正文，
        // 全程摊开会把每回合正文淹没在几百字原始推理里（2026-11-26 PM 验收噪音项）
        const wrap = el('details', 'ac-think');
        wrap.open = true;
        wrap.appendChild(el('summary', 'ac-think-label', t('thinking', '思考过程')));
        this.activeThinkBody = el('div', 'ac-think-body', '');
        wrap.appendChild(this.activeThinkBody);
        this.$col.appendChild(wrap);
        this.activeThink = wrap;
        this.activeThinkText = '';
        this.scrollBottom();
    };

    AgentChatApp.prototype.beginAssistantStream = function () {
        // BUG-342b（2026-12-03 sess2728 用户实证）：新正文气泡出生前必须收尾存活工具块。
        // 原实现工具块只在「非 assistant 消息」边界收尾——agentic loop 内全程
        // assistant/tool 行交替，回合内永不触发：第二轮起的工具调用全部追加进
        // 第一个（最早、最靠上的）工具块，形成「工具调用在底部累积」的秩序错乱。
        // 收尾后后续 appendToolStep 经 ensureToolsBlock 开新块，落在新正文下方。
        if (this.activeTools) this.finalizeToolsBlock();
        const wrap = el('div', 'ac-msg ac-msg-assistant');
        const head = el('div', 'ac-msg-head');
        head.appendChild(el('div', 'ac-avatar', 'W'));
        head.appendChild(el('span', 'ac-msg-meta', t('agentTag', 'Agent')));
        wrap.appendChild(head);
        const md = el('div', 'ac-md');
        wrap.appendChild(md);
        const caret = el('span', 'ac-caret');
        md.appendChild(caret);
        this.$col.appendChild(wrap);
        this.scrollBottom();
        this.activeMd = md;
        this.activeCaret = caret;
        this.activeText = '';
        this._revealed = 0;
        return md;
    };

    /* BUG-287a：流式绑定活性检查与重绑——mid-turn 会话切换后 $col 重建，
       旧 activeMd 成 detached 死节点：chunk 处理器因 activeMd 非 null 不重建气泡，
       回复渲染进死节点永久隐形（completed 兜底被 activeText 非空抑制、
       _patchLastTurnUsage 水位毒化轮询亦不再补拉）。
       重绑语义：累积文本保留（用户已看到的部分不丢），_revealed 归零
       打字机从重新长出的气泡头部平滑重现，后续 chunk 自然续写。 */
    AgentChatApp.prototype._ensureLiveStream = function () {
        if (this.activeMd && this.activeMd.isConnected) return;
        var keepText = this.activeText || '';
        this.activeMd = null;
        this.activeCaret = null;
        this.beginAssistantStream();
        this.activeText = keepText;
    };

    /* 上游粒度兜底：部分供应商（如 magpie→Baidu）把整段正文合成一个
       delta 一次性下发，逐 token 渲染会退化成「末尾整块蹦出」。
       这里对已到达文本做轻量打字机揭示（~330字/秒），流式模型下
       揭示速度远高于到达速度、观感无差异；粗粒度上游则平滑呈现。 */
    AgentChatApp.prototype._pumpReveal = function () {
        if (this._revealTimer) return;
        var self = this;
        this._revealTimer = setInterval(function () {
            if (!self.activeMd) {
                clearInterval(self._revealTimer);
                self._revealTimer = null;
                return;
            }
            var target = (self.activeText || '').length;
            if ((self._revealed || 0) >= target) return;
            self._revealed = Math.min(target, (self._revealed || 0) + 30);
            self.updateAssistantStream();
        }, 90);
    };

    // BUG-16（2026-11-28 立法）：<!--SOP:/--> <!--REFLECT:--> 是机器可读反思
    // 通道，收割沉淀后不应渲染——markdown 安全渲染按纯文本原样展示注释块，
    // 用户看到机器废料。流式打字机/终态替换走同一出口，在此统一剥除。
    // 未闭合尾部（流式截断）从标记起始剥到文末；DB 原文不动。
    // 2026-11-29 增补 NEED_CAPABILITY（职责边界拒绝标记）：正文剥除，另渲染切换按钮。
    function stripReflectionMarkupJS(text) {
        if (!text || (text.indexOf('<!--SOP:') === -1 && text.indexOf('<!--REFLECT:') === -1
            && text.indexOf('<!--NEED_CAPABILITY:') === -1)) return text;
        let out = text.replace(/<!--(?:SOP|REFLECT|NEED_CAPABILITY):[^>]*-->[\s\S]*?<!--\/(?:SOP|REFLECT|NEED_CAPABILITY)-->/g, '');
        out = out.replace(/<!--(?:SOP|REFLECT|NEED_CAPABILITY):[^>]*-->[\s\S]*$/g, '');
        return out.replace(/\n{3,}/g, '\n\n').trim();
    }

    // 从原文提取 NEED_CAPABILITY 标记（{cap, note}），无则返回 null
    function extractNeedCapability(text) {
        if (!text) return null;
        const m = /<!--NEED_CAPABILITY:([a-z_]+)-->([\s\S]*?)<!--\/NEED_CAPABILITY-->/.exec(text);
        if (!m) return null;
        return { cap: m[1], note: (m[2] || '').trim() };
    }

    AgentChatApp.prototype.updateAssistantStream = function () {
        if (!this.activeMd) return;
        // 重建 markdown；caret 保留在末尾。只渲染已揭示前缀（打字机兜底）
        const caret = this.activeCaret;
        let shown = this.activeText || '';
        if (this._revealed != null && this._revealed < shown.length) {
            shown = shown.slice(0, this._revealed);
        }
        shown = stripReflectionMarkupJS(shown);
        this.activeMd.innerHTML = '';
        renderMarkdown(this.activeMd, shown);
        if (caret) this.activeMd.appendChild(caret);
        this.scrollBottom();
    };

    AgentChatApp.prototype.flushAssistantStream = function () {
        if (this._mdFrame) { cancelAnimationFrame(this._mdFrame); this._mdFrame = 0; }
        if (this._revealTimer) { clearInterval(this._revealTimer); this._revealTimer = null; }
        this._revealed = (this.activeText || '').length;
        this.updateAssistantStream();
        if (this.activeCaret && this.activeCaret.parentNode) {
            this.activeCaret.parentNode.removeChild(this.activeCaret);
        }
        // 职责边界拒绝标记 → 一键切换按钮（流式出口：从原始 activeText 提取）
        try {
            var needCap = extractNeedCapability(this.activeText || '');
            if (needCap && this.activeMd) {
                this.renderCapabilitySwitch(this.activeMd, needCap.cap, needCap.note);
            }
        } catch (e) {}
        this.activeMd = null;
        this.activeCaret = null;
    };

    AgentChatApp.prototype.queueStreamRender = function () {
        if (this._mdFrame) return;
        this._mdFrame = requestAnimationFrame(() => {
            this._mdFrame = 0;
            this.updateAssistantStream();
        });
    };

    /* 会话忙碌前置提示：_sessions 缓存里 activity_status=running 且活性新鲜
       （<300s，与服务端 guard_concurrent/侧栏色点同口径）→ 本地拦截不发任务。
       缓存最多滞后 ~20s，服务端护栏仍是兜底。返回 true=已拦截。 */
    AgentChatApp.prototype._sessionBusyHint = function () {
        var sid = this.sessionId || 0;
        if (sid <= 0) return false;
        var s = (this._sessions || []).find(function (x) { return parseInt(x.session_id, 10) === sid; });
        var at = s ? parseInt(s.activity_at || 0, 10) : 0;
        if (s && s.activity_status === 'running' && at > 0
            && (Math.floor(Date.now() / 1000) - at) < 300) {
            this.appendMessage('assistant', '会话正在处理中，请等待当前回合完成后再发送。', { meta: '智能体' });
            return true;
        }
        return false;
    };

    AgentChatApp.prototype.send = function () {
        const text = (this.$input.value || '').trim();
        const hasImages = this.pendingImages.length > 0;
        if ((!text && !hasImages) || this.sending) return;

        // 斜杠命令拦截（客户端执行，不发给模型）
        if (text.startsWith('/') && !hasImages) {
            const handled = this.execSlashCommand(text);
            if (handled) {
                this.$input.value = '';
                this.autosize();
                return;
            }
        }

        // 会话忙碌拦截：必须在 appendMessage('user') 之前，否则用户消息成幽灵气泡
        if (this._sessionBusyHint()) return;

        const displayText = text || '（图片）';
        const turnMentions = this.pendingMentions.slice();
        const turnImages = this.pendingImages.slice();
        this.appendMessage('user', displayText, { images: turnImages });
        this.scrollBottom(true); // 自己发的消息必到底（即使此前上翻阅读）
        this.$input.value = '';
        this.pendingMentions = [];
        this.pendingImages = [];
        this.renderMentionStrip();
        this.renderImageStrip();
        this.renderMentionStrip();
        this.autosize();
        this.sending = true;
        this.$send.disabled = true;
        this.$stop.classList.add('show');

        var self = this;
        // 归档会话恢复闭环：向已归档会话发消息时先恢复（归档≠只读）
        if (this._sessionArchived && this.sessionId > 0) {
            this._sessionArchived = false;
            this.renderArchivedHint();
            apiPost(this.apiBase + '/unarchive', { session_id: this.sessionId })
                .then(function () { self.loadSessions(); })
                .catch(function () { /* 恢复失败不阻塞发送 */ });
        }
        this.startChatTurn(text || '请分析我发送的图片', turnMentions, turnImages)
            .catch(function (err) {
                self.sending = false;
                self.$stop.classList.remove('show');
                self.updateSendState();
                self.appendMessage('assistant', t('sendFailed', 'Send failed: ') + (err && err.message ? err.message : String(err)));
            });
        // sending 保持到 finishTurn（流真正结束）
    };

    /* ---------- 斜杠命令执行 ---------- */

    AgentChatApp.prototype.execSlashCommand = function (text) {
        const parts = text.split(/\s+/);
        const cmd = (parts[0] || '').toLowerCase();
        const arg = parts.slice(1).join(' ').trim();
        const self = this;
        const needSession = function () {
            if (!self.sessionId) {
                self.appendMessage('assistant', '（当前无会话，请先发送一条消息建立会话）');
                return true;
            }
            return false;
        };
        switch (cmd) {
            case '/new':
                this.newChat();
                return true;
            case '/clear':
                if (needSession()) return true;
                // BUG-42：原生 confirm → agentConfirm 非阻塞弹层
                window.agentConfirm('将清空当前会话的全部历史消息（不可恢复），继续？', function () {
                    apiPost(self.apiBase + '/clear?session_id=' + self.sessionId, {}).then(function (res) {
                        if (res && res.success) {
                            self.sessionId = 0;
                            self.clearMessages();
                            self.loadSessions();
                        } else {
                            self.appendMessage('assistant', '清除失败：' + ((res && res.msg) || 'unknown'));
                        }
                    });
                });
                return true;
            case '/export':
                if (needSession()) return true;
                apiGet(this.apiBase + '/export?session_id=' + this.sessionId).then(function (res) {
                    if (res && res.success && res.data && res.data.markdown) {
                        const blob = new Blob([res.data.markdown], { type: 'text/markdown;charset=utf-8' });
                        const a = document.createElement('a');
                        a.href = URL.createObjectURL(blob);
                        a.download = 'session-' + self.sessionId + '.md';
                        a.click();
                        URL.revokeObjectURL(a.href);
                        // BUG-30：浏览器下载静默进行——无用户可见反馈时用户以为命令哑弹
                        notify('会话已导出 session-' + self.sessionId + '.md（下载已开始）', 'success');
                    } else {
                        self.appendMessage('assistant', '导出失败：' + ((res && res.msg) || 'unknown'));
                    }
                });
                return true;
            case '/compact':
                if (needSession()) return true;
                // 压缩改写历史、原文不可恢复——与 /rewind 同级确认（BUG-42：非阻塞弹层）
                window.agentConfirm('将把当前会话历史压缩为摘要，原始消息不可恢复，继续？', function () {
                    apiPost(self.apiBase + '/compact', { session_id: self.sessionId }).then(function (res) {
                        // 先重载再补确认：appendMessage 后立即 openSession 会被 clearMessages 抹掉（136ms 闪现实测）
                        var txt = res && res.success ? '✅ ' + (res.msg || '已压缩') : '❌ ' + ((res && res.msg) || '压缩失败');
                        if (res && res.success) {
                            Promise.resolve(self.openSession(self.sessionId)).then(function () {
                                self.appendMessage('assistant', txt);
                            });
                        } else {
                            self.appendMessage('assistant', txt);
                        }
                    });
                });
                return true;
            case '/detached':
                if (needSession()) return true;
                this.runDetachedTurn(arg);
                return true;
            case '/rewind':
                if (needSession()) return true;
                window.agentConfirm('将删除该会话的最后一轮对话（消息不可恢复），继续？', function () {
                    apiPost(self.apiBase + '/rewind', { session_id: self.sessionId }).then(function (res) {
                        var txt = res && res.success ? '⏪ ' + (res.msg || '已回退') : '❌ ' + ((res && res.msg) || '回退失败');
                        if (res && res.success) {
                            Promise.resolve(self.openSession(self.sessionId)).then(function () {
                                self.appendMessage('assistant', txt);
                            });
                        } else {
                            self.appendMessage('assistant', txt);
                        }
                    });
                });
                return true;
            case '/fork':
                if (needSession()) return true;
                apiPost(this.apiBase + '/fork', { session_id: this.sessionId }).then(function (res) {
                    if (res && res.success && res.data && res.data.session_id) {
                        // 分叉意图=在新分支上继续：直接切入新会话（2026-11-26 PM 验收。
                        // 此前停留原会话+侧栏不可见+确认消息不可点，分叉产物实质断头）
                        self.appendMessage('assistant', '⑂ 已分叉为新会话 #' + res.data.session_id + '，正在切入…');
                        self.openSession(parseInt(res.data.session_id, 10));
                    } else {
                        self.appendMessage('assistant', '❌ 分叉失败：' + ((res && res.msg) || 'unknown'));
                    }
                });
                return true;
            case '/archive':
                if (needSession()) return true;
                window.agentConfirm('归档后会话将从列表中隐藏（数据保留），可在左侧「已归档」按钮中查看和恢复，继续？', function () {
                    apiPost(self.apiBase + '/archive', { session_id: self.sessionId }).then(function (res) {
                        self.appendMessage('assistant', res && res.success ? '🗄 ' + (res.msg || '已归档') : '❌ ' + ((res && res.msg) || '归档失败'));
                        if (res && res.success) { self.newChat(); self.loadSessions(); self.appendMessage('assistant', '🗄 ' + (res.msg || '已归档')); }
                    });
                });
                return true;
            case '/wm':
                this.toggleWorkModeMenu(null);
                return true;
            case '/tier':
                if (arg === 'ask' || arg === 'plan' || arg === 'code') {
                    this.execTier = arg;
                    this.syncTierChips();
                    if (this.sessionId) this.persistSessionConfig({ exec_tier: arg });
                    this.appendMessage('assistant', '⚡ 执行档位 → ' + arg);
                } else {
                    this.appendMessage('assistant', '用法：/tier ask|plan|code（当前 ' + this.execTier + '）');
                }
                return true;
            case '/kb':
                this.toggleKbMenu(null);
                return true;
            case '/usage':
                if (needSession()) return true;
                apiGet(this.apiBase + '/usage?session_id=' + this.sessionId).then(function (res) {
                    const d = (res && res.data) || {};
                    // BUG-332（2026-12-03 R208）：成本 canon USD + 分位以下精度阶梯
                    // （免费层微调成本 $0.00184 这类恒显 0 等于零信息）
                    var costVal = parseFloat(d.cost) || 0;
                    var costText = costVal <= 0 ? '0' : (costVal < 0.01 ? String(Math.round(costVal * 1000000) / 1000000) : costVal.toFixed(2));
                    self.appendMessage('assistant',
                        '📊 本会话用量：调用 ' + (d.calls || 0) + ' 次 · tokens ' + (d.total_tokens || 0)
                        + '（入 ' + (d.prompt_tokens || 0) + ' / 出 ' + (d.completion_tokens || 0) + '）'
                        + ' · 成本 $' + costText + ' · 失败 ' + (d.failed || 0));
                });
                return true;
            case '/model':
                // 打开模型选择器弹层（原生 select focus 无视觉反馈，用户以为没反应）
                if (this.modelPicker && this.modelPicker.btn) {
                    this.modelPicker.btn.click();
                } else if (this.$model) {
                    this.$model.focus();
                    this.$model.click && this.$model.click();
                }
                return true;
            case '/help':
                this.appendMessage('assistant', '可用命令：\n' + this.SLASH_COMMANDS().map(function (c) { return c.cmd + ' — ' + c.desc; }).join('\n'));
                return true;
            default:
                return false; // 未知命令按普通消息发出
        }
    };

    AgentChatApp.prototype.stop = function () {
        try {
            if (this.activeStream && typeof this.activeStream.cancel === 'function') {
                this.activeStream.cancel('user_requested');
            }
        } catch (e) {}
        // 用户已点击停止：立刻隐藏 stop 按钮（乐观 UI）——
        // 服务端 cancelled 事件回达前用户不应再看到可点的 stop；
        // finishTurn 时再 remove 一次兜底也无副作用（classList.remove 幂等）
        if (this.$stop) this.$stop.classList.remove('show');
        // 兜底结算（2026-11-26 PM 验收 P1：取消后输入区永久卡死）。
        // cancelled 事件依赖服务端确认沿流回达——确认丢失/流已断裂时永不到达，
        // 停止钮长亮、发送钮永禁，用户只剩刷新页面一条路。
        // 用户点停止的意图就是「立刻还我输入区」：2.5s 未获确认即本地结算。
        // 已结算后定时器因 sending=false 自然空转，与正常确认路径无争。
        var self = this;
        if (this.sending && !this._stopFallbackTimer) {
            this._stopFallbackTimer = setTimeout(function () {
                self._stopFallbackTimer = null;
                if (self.sending) {
                    self.flushAssistantStream();
                    self.finishTurn({});
                }
            }, 2500);
        }
    };

    AgentChatApp.prototype.startChatTurn = function (message, mentions, images, extraInput) {
        var self = this;
        // BUG-287b：新回合起跑前必须清偿上一回合的 stop 兜底定时器——
        // 否则旧定时器在新回合窗口内点火，flushAssistantStream 截断揭示+
        // finishTurn 误结算新回合（sending=false/stop 隐藏/轮询闸开=重复气泡）。
        if (this._stopFallbackTimer) { clearTimeout(this._stopFallbackTimer); this._stopFallbackTimer = null; }
        // 回合消息水位：finishTurn 用量回显据此识别「本回合新消息」
        this._turnMsgMark = this._lastMsgId || 0;
        // 回合归属锁定：发送瞬间的会话即回合归属（0=新会话态，待 agent_info 解析）
        this._turnOriginSid = this.sessionId || 0;
        this._turnSid = 0;
        return getRuntimeApi().then(function (api) {
            const input = {
                message: message,
                request_id: 'agent_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 10),
                channel: 'web',
                context_id: getContextId(),
            };
            if (self.sessionId) input.session_id = self.sessionId;
            if (self.projectId) input.project_id = self.projectId;
            if (self.roleId) input.role_id = self.roleId;
            if (self.roleCode) input.role_code = self.roleCode;
            if (self.agentCode) input.agent_code = self.agentCode;
            if (self.modelCode) input.model_code = self.modelCode;
            // OPS 对齐字段
            if (self.workMode) input.work_mode = self.workMode;
            if (self.execTier) input.exec_tier = self.execTier;
            if (mentions && mentions.length) input.mentions = mentions;
            if (images && images.length) input.images = images;
            if (self.kbIds && self.kbIds.length) input.kb_ids = self.kbIds;
            // 沙盒开关：仅个人会话下发（项目会话由项目配置锁定，服务端忽略）
            if (!self.projectId) input.sandbox = self.sandboxOn !== false;
            // 目标循环（OPS goal_loop）：开启后服务端多轮推进至「目标达成」/轮数上限
            if (self.goalLoop) input.goal_loop = true;
            // BUG-284：choice_answer 等调用方扩展字段（meta_json_extra 经服务端白名单校验）
            if (extraInput && typeof extraInput === 'object') {
                Object.keys(extraInput).forEach(function (k) {
                    if (extraInput[k] !== undefined && extraInput[k] !== null) input[k] = extraInput[k];
                });
            }

            return api.resource('runtime_task').start({
                type_code: 'agent.chat_turn',
                input: input,
            }, { silent: true }).then(function (raw) {
                const handle = normalizeTaskHandle(raw);
                self.taskHandle = handle;
                try {
                    sessionStorage.setItem(ACTIVE_TASK_KEY, JSON.stringify({
                        task_id: handle.task_id,
                        lease_id: handle.lease_id,
                        stream_channel: handle.stream_channel,
                        message: message,
                        // BUG-PM-05 修复（#16 恢复占位残余）：既有会话发送时即刻记录
                        // session_id——恢复流终态 replay 不一定回 agent_info/completed
                        // 的 session_id，缺它 finishTurn 走不进 openSession 刷服务端
                        // 历史，本地占位气泡（用户消息回显+流式残影）永久残留。
                        session_id: self.sessionId || 0,
                    }));
                } catch (e) {}
                try {
                    self.bindStream(api, handle);
                } catch (streamErr) {
                    // 流绑定失败：清掉恢复占位，避免下次打开误恢复一个从未订阅的任务
                    try { sessionStorage.removeItem(ACTIVE_TASK_KEY); } catch (e) {}
                    throw streamErr;
                }
                return handle;
            });
        });
    };

    AgentChatApp.prototype.bindStream = function (api, handle) {
        var self = this;
        const stream = api.createStream(handle.stream_channel, {
            task_id: handle.task_id,
            lease_id: handle.lease_id,
        }, {
            eventTypes: [
                'attempt_reset', 'chunk', 'thinking', 'agent_info', 'tool_call', 'tool_result', 'content_replace',
                'tool_request', 'iteration', 'agent_status', 'llm_retry', 'llm_failover',
                'team_dispatch', 'mention_reply', 'dispatch_result', 'approval_request', 'approval_result', 'goal_round',
                'done', 'completed', 'failed', 'cancelled',
                'expired', 'recovery_unsafe', 'event_backlog_limit', 'terminal',
            ],
            storageKey: 'agent-chat:' + handle.task_id,
        });
        this.activeStream = stream;

        let finished = false;

        const onPayload = function (fn) {
            return function (event) { fn(streamPayload(event)); };
        };

        stream.addEventListener('attempt_reset', function () {
            self.activeMd = null;
            self.activeText = '';
            self._revealed = 0;
            self.activeThink = null;
            self.activeThinkBody = null;
            self.activeThinkText = '';
            self.activeTools = null;
            self.activeToolsSteps = null;
            self.activeToolsLabel = null;
            self.activeToolsCnt = null;
            self.activeToolsRunning = 0;
        });
        stream.addEventListener('thinking', onPayload(function (p) {
            const piece = p.content || p.chunk || '';
            if (!piece || !self._turnVisible()) return;
            self.ensureThinkBlock();
            self.activeThinkText += piece;
            self.activeThinkBody.textContent = self.activeThinkText;
            self.scrollBottom();
        }));
        stream.addEventListener('tool_request', onPayload(function (p) {
            // 模型决策调用工具：立即展开过程块，步骤由随后的 tool_call 逐个填充
            if (!self._turnVisible()) return;
            self.ensureToolsBlock();
        }));
        stream.addEventListener('iteration', onPayload(function (p) {
            self.appendEvent('dispatch', { text: '🔁 ' + (p.iteration || '?') + '/' + (p.max || '?') });
        }));
        // agent_status(2026-11-27 UX 重构,对标 Claude Code):驱动输入框上方常驻状态行,
        // 让用户在等待期明确知道 agent 在干嘛。不再在消息流追加噪音行——
        // 状态是瞬态的,回合结束即消失,不应永久残留
        stream.addEventListener('agent_status', onPayload(function (p) {
            const msg = p.message || p.status || '';
            if (!msg) return;
            self._setStatusLine(String(msg));
        }));
        // BUG-27：渠道退避/换模型期间状态行必须说人话——此前用户面对静态
        // 「正在思考…」死等数分钟，不知道平台正在为他重试/换血（2026-11-29
        // 实测 glm-5.3-flash 熔断期 60s+ 零字节零解释）。重试与 failover
        // 是韧性机制的功劳，藏起来反而像平台卡死。
        stream.addEventListener('llm_retry', onPayload(function (p) {
            const catMap = { overloaded: '渠道繁忙', timeout: '响应超时', network: '网络波动', quota: '额度受限', rate_limit: '限流' };
            const cat = catMap[p.category] || '渠道异常';
            const sleepTxt = p.sleep ? ('，' + p.sleep + 's 后重试') : '';
            self._setStatusLine('⚠ ' + cat + sleepTxt + '（第 ' + (p.attempt || '?') + ' 次）…');
        }));
        stream.addEventListener('llm_failover', onPayload(function (p) {
            // BUG-353：failover 术语裸泄内部模型码——用户只需感知换路动作与模型家族，
            // 版本碎片后缀（4.7/5.5-flash-preview）是供应商路由噪音。
            const familyName = function (code) {
                const leaf = String(code || '').split('/').pop();
                const m = /^(glm|claude|gemini|gpt|qwen|deepseek|kimi|grok|ernie|minimax|llama|mistral)/i.exec(leaf);
                const fam = m ? m[1].toLowerCase() : '';
                const famMap = { glm: 'GLM', claude: 'Claude', gemini: 'Gemini', gpt: 'GPT', qwen: 'Qwen', deepseek: 'DeepSeek', kimi: 'Kimi', grok: 'Grok', ernie: '文心', minimax: 'MiniMax', llama: 'Llama', mistral: 'Mistral' };
                return famMap[fam] || '';
            };
            const toFam = familyName(p.to);
            const toTxt = toFam ? (' ' + toFam) : '';
            if (p.outcome === 'success') {
                self._setStatusLine('⚡ 已切换备用通道' + toTxt + '，继续生成…');
            } else {
                self._setStatusLine('⚠ 当前通道异常，正在切换备用通道' + toTxt + '…');
            }
        }));
        stream.addEventListener('chunk', onPayload(function (p) {
            const chunk = p.chunk || '';
            if (!chunk || !self._turnVisible()) return;
            // BUG-342c（2026-12-03 sess2728 用户实证）：agentic loop 迭代边界检测。
            // 单 iteration 内正文 chunk 恒先于该轮 tool_call 事件——故工具块存活时
            // 再收到正文 chunk，必是新 iteration 的正文。原实现续写进上一 iteration
            // 的气泡（位于工具块上方），实时流呈现「多轮正文糊成一团、工具调用全部
            // 沉底」与回放形态不一致。边界动作：归档旧气泡正文 → 收尾工具块 →
            // 新气泡在工具块下方出生，与 DB 真实序（正文→工具→正文→工具）一致。
            if (self.activeTools) {
                self.flushAssistantStream();
                self.finalizeToolsBlock();
                self.activeText = '';
                self._revealed = 0;
            }
            // BUG-287a：activeMd 可能已被会话切换 detach——非 null 但死了，
            // 必须经活性检查重绑而非直接续写死节点
            if (!self.activeMd) self.beginAssistantStream();
            else if (!self.activeMd.isConnected) self._ensureLiveStream();
            self.activeText += chunk;
            self.queueStreamRender();
            self._pumpReveal();
        }));
        stream.addEventListener('content_replace', onPayload(function (p) {
            // 输出校验回路终态替换：SSE 流式下发的是模型原文，落库前被 turn.before_finish
            // 改写（补全落款/编号等硬保证）——用终态全文替换已渲染内容，免刷新即见补全版
            if (typeof p.content !== 'string' || p.content === '' || !self._turnVisible()) return;
            if (!self.activeMd) self.beginAssistantStream();
            else if (!self.activeMd.isConnected) self._ensureLiveStream();
            self.activeText = p.content;
            self._revealed = p.content.length;
            if (self._mdFrame) { cancelAnimationFrame(self._mdFrame); self._mdFrame = 0; }
            self.updateAssistantStream();
        }));
        stream.addEventListener('agent_info', onPayload(function (p) {
            if (p.session_id) self._adoptTurnSession(p.session_id);
            self.appendEvent('agent', { text: (p.role_name || p.agent_code || 'agent') + ' ' });
        }));
        stream.addEventListener('tool_call', onPayload(function (p) {
            if (!self._turnVisible()) return;
            self.appendToolStep(p);
        }));
        stream.addEventListener('tool_result', onPayload(function (p) {
            if (!self._turnVisible()) return;
            self.resolveToolStep(p);
            // 任务清单：todo.write/read 结果携带 todos 快照 → 面板实时更新
            if (p.result && Array.isArray(p.result.todos)) {
                self.setTodos(p.result.todos);
            }
            // 选择问题卡：chat.ask 结果即卡片渲染数据——投向当前会话时即时渲染（不等 8s 轮询）
            if (p.skill_code === 'chat.ask' && p.success && p.result && Array.isArray(p.result.questions)) {
                if (parseInt(p.result.target_session_id, 10) === parseInt(self.sessionId, 10)) {
                    self.appendChoiceCard({
                        question_id: p.result.question_id,
                        asker: p.result.asker || {},
                        questions: p.result.questions,
                        status: 'pending'
                    });
                }
            }
        }));
        stream.addEventListener('team_dispatch', onPayload(function (p) {
            self.appendEvent('dispatch', { text: t('teamDispatch', 'dispatch') + ' ', code: (p.line || '') });
        }));
        stream.addEventListener('mention_reply', onPayload(function (p) {
            // 组织外 @ 应答：被 @ 角色以 assistant 身份补写的消息（含自报身份与缺失信息清单）
            if (!self._turnVisible()) return;
            const who = [p.role_name, p.agent_code].filter(Boolean).join(' · ');
            self.appendMessage('assistant', p.text || '', { meta: who || 'agent' });
        }));
        stream.addEventListener('dispatch_result', onPayload(function (p) {
            // sync/interrupt 档派单结果实时回流（与 queue 档 writeback system 消息同构）
            if (!self._turnVisible()) return;
            self.appendMessage('system', p.text || '', { meta: '协作回流' });
        }));
        stream.addEventListener('approval_request', onPayload(function (p) {
            if (!self._turnVisible()) return;
            // BUG-287e：req_id 去重（与历史回填路径 L4064 同口径）——流重连/事件
            // 重放可重复投递同一审批，重复卡片各有独立倒计时与活按钮，批准其一
            // 另一张仍可点（服务端拒绝后才死）=双胞胎幽灵卡。
            if (p.req_id && self.$col.querySelector('.ac-approval[data-req-id="' + p.req_id + '"]')) return;
            self.appendApprovalCard(p);
        }));
        stream.addEventListener('approval_result', onPayload(function (p) {
            if (!self._turnVisible()) return;
            self.resolveApprovalCard(p.req_id, p.decision);
        }));
        stream.addEventListener('goal_round', onPayload(function (p) {
            self.appendEvent('dispatch', { text: '🎯 ' + t('goalRound', 'goal round') + ' ', code: (p.round || '?') + '/' + (p.max || '?') });
        }));
        stream.addEventListener('done', function () {});
        stream.addEventListener('completed', onPayload(function (p) {
            const result = p.result || {};
            if (result.session_id) self._adoptTurnSession(result.session_id);
            self.flushAssistantStream();
            if (result.goal && result.goal.rounds) {
                self.appendEvent('dispatch', { text: '🎯 goal ' + result.goal.rounds + '/' + result.goal.max + (result.goal.done ? ' ✓' : '') });
            }
            if (!self.activeMd && typeof result.message === 'string' && result.message !== ''
                && !(self.activeText || '').trim() && self._turnVisible()) {
                self.appendMessage('assistant', result.message);
            }
            finished = true;
            self.finishTurn({});
        }));
        stream.addEventListener('failed', onPayload(function (p) {
            self.flushAssistantStream();
            // BUG：任务终态 failed 帧载荷是 {status,result,error_code,reason}（ResumableTaskRunnerStore
            // persistTerminalResult），p.error/p.message 恒空串——恒落成 'generation failed' 裸 fallback。
            // 参照 ai-chat.js taskFailureMessage 口径：reason 在前、error_code 兜底补齐。
            const errText = String((p && (p.reason || p.error || p.message)) || (p && p.error_code ? '(' + p.error_code + ')' : '') || 'generation failed');
            // OPS「继续」对齐：工具轮数上限不是普通错误——友好提示 + 一键续跑
            // （后端已把 finish=max_steps 写进最后一条助手消息，刷新后仍可从操作条续跑）
            if (!self._turnVisible()) { finished = true; self.finishTurn({}); return; }
            if (errText.indexOf('maximum iteration count') >= 0) {
                const wrap = self.appendMessage('assistant',
                    '已达到单回合工具调用上限（5 轮），已有进展与上下文都已保留。点击「继续」让智能体接着推进。',
                    { meta: '智能体' });
                const cacts = el('div', 'ac-msg-acts');
                const ct = el('button', 'ac-act', '▶ 继续');
                ct.type = 'button';
                ct.title = '以上下文继续推进（相当于发送「继续」）';
                ct.addEventListener('click', function () {
                    self.$input.value = '继续';
                    self.send();
                });
                cacts.appendChild(ct);
                wrap.appendChild(cacts);
            } else {
                self.appendMessage('assistant', self._friendlyTurnError(errText), { meta: '智能体 · 回合失败' });
            }
            finished = true;
            self.finishTurn({});
        }));
        stream.addEventListener('cancelled', function () {
            self.flushAssistantStream();
            if (self._turnVisible()) self.appendMessage('assistant', t('cancelled', '(cancelled)'));
            finished = true;
            self.finishTurn({});
        });
        stream.addEventListener('expired', function () {
            self.flushAssistantStream();
            if (self._turnVisible()) self.appendMessage('assistant', t('expired', '(task expired, please retry)'));
            finished = true;
            self.finishTurn({});
        });
        stream.addEventListener('event_backlog_limit', function () {
            if (self._turnVisible()) self.appendMessage('assistant', t('backlogLimit', '(事件积压超限，过程展示可能不完整)'));
        });
        stream.addEventListener('terminal', function () {
            if (!finished) {
                self.flushAssistantStream();
                self.finishTurn({});
            }
        });

        Promise.resolve(stream.start && stream.start()).catch(function (err) {
            if (!finished) {
                self.flushAssistantStream();
                if (self._turnVisible()) self.appendMessage('assistant', t('streamFailed', 'Stream failed: ') + (err && err.message ? err.message : err));
                self.finishTurn({});
            }
        });
    };

    /* 回合失败友好文案：后端 error 常是裸英文/空串，映射成可操作的中文提示，
       原始信息保留在括号内便于排查 */
    AgentChatApp.prototype._friendlyTurnError = function (errText) {
        var raw = String(errText || '').trim();
        var low = raw.toLowerCase();
        var map = [
            [/maximum iteration count/, null], // 由上层「继续」流程处理，不会到这
            [/quota|429|rate.?limit|usage limit|too many|配额|限流/, '模型配额已用尽或触发限流，请稍后重试或切换其他模型'],
            [/401|unauthorized|invalid.{0,20}(api.?key|key|token)|authentication|密钥/, '模型 API 密钥无效或已过期，请检查后台供应商配置'],
            [/timeout|timed?\s*out|deadline exceeded/, '模型响应超时，请稍后重试'],
            [/empty reply|no content|answered nothing|generation failed|^$|^error:?$/, '模型未返回有效内容（可能是配额不足、密钥失效或上游繁忙），请切换模型或稍后重试'],
            [/could not be completed|required tool call/, '所需工具调用未能完成（技能缺失或权限不足），请检查角色技能配置'],
            [/network|connection|econnrefused|enotfound|socket|fetch failed/, '网络异常，请检查连接后重试'],
            [/context.{0,20}(length|window|exceed)|token.{0,20}(limit|exceed)|too long/, '上下文超出模型长度限制，可试试「压缩」会话或开启新会话'],
        ];
        for (var i = 0; i < map.length; i++) {
            if (map[i][0].test(low)) {
                var hint = map[i][1];
                if (hint === null) continue;
                return hint + (raw && raw !== 'generation failed' ? '（' + raw.slice(0, 120) + '）' : '');
            }
        }
        return '生成失败：' + (raw || '未知错误');
    };

    AgentChatApp.prototype.rememberActiveTaskSession = function (sessionId) {
        try {
            const raw = sessionStorage.getItem(ACTIVE_TASK_KEY);
            if (!raw) return;
            const info = JSON.parse(raw);
            if (info && info.task_id) {
                info.session_id = sessionId;
                sessionStorage.setItem(ACTIVE_TASK_KEY, JSON.stringify(info));
            }
        } catch (e) {}
    };

    AgentChatApp.prototype.finishTurn = function () {
        // BUG-287b：回合终态清偿 stop 兜底定时器——已结算回合的定时器不许存活，
        // 否则它在下一回合窗口内点火误杀（新回合 sending=true 时守卫失效反成杀手）。
        if (this._stopFallbackTimer) { clearTimeout(this._stopFallbackTimer); this._stopFallbackTimer = null; }
        this.taskHandle = null;
        this.activeStream = null;
        // 思考块随回合归档：自动收起（保留可点开），释放引用，下一回合新建独立块
        if (this.activeThink && this.activeThink.tagName === 'DETAILS') {
            this.activeThink.open = false;
        }
        this.activeThink = null;
        this.activeThinkBody = null;
        this.activeThinkText = '';
        // 工具块收尾：未结算步骤标「未返回结果」，标签转完成态，DOM 保留供查看
        this.finalizeToolsBlock();
        this.sending = false;
        this.updateSendState();
        this.$stop.classList.remove('show');
        // 回合结算即恢复结束:同步隐藏顶部恢复 banner(无论是否真是恢复回合)
        this._hideResumeBanner();
        // 回合状态行同时清空——状态是瞬态的,回合结束即消失
        this._clearStatusLine();
        const resumeSessionId = this._resumeSessionId || 0;
        this._resumeSessionId = 0;
        try { sessionStorage.removeItem(ACTIVE_TASK_KEY); } catch (e) {}
        if (resumeSessionId > 0) {
            // 恢复的任务已落库：用服务端历史为准，避免占位气泡残留；
            // 但用户已切走回合会话时不抢导航（仅刷新列表）
            var boundSid = parseInt(this._turnSid || this._turnOriginSid || resumeSessionId, 10) || resumeSessionId;
            var curSid = parseInt(this.sessionId, 10) || 0;
            var stillHere = !curSid || curSid === boundSid || curSid === resumeSessionId;
            if (stillHere) {
                this.openSession(resumeSessionId);
            } else {
                this.loadSessions();
                this.syncSessionBadge();
            }
            return;
        }
        this.loadSessions();
        this._patchLastTurnUsage();
        this.scrollBottom();
        this.$input.focus();
        // BUG-287d：排队答案回合接续——busy 期间用户提交的选择卡答案已落库
        // 并入队（submitChoiceAnswer），回合终态自动接续起跑，答案必然得到响应。
        if (!this.sending && this._queuedChoiceTurns && this._queuedChoiceTurns.length) {
            var queued = this._queuedChoiceTurns.shift();
            if (queued && queued.text) {
                this.sending = true;
                this.$send.disabled = true;
                this.$stop.classList.add('show');
                var selfQ = this;
                this.startChatTurn(queued.text, null, null, queued.extra || null)
                    .catch(function (err) {
                        selfQ.sending = false;
                        selfQ.$stop.classList.remove('show');
                        selfQ.updateSendState();
                        selfQ.appendMessage('assistant', '发送失败：' + (err && err.message ? err.message : String(err)) + (err && err.details ? ' · ' + err.details : ''));
                    });
            }
        }
    };

    /* 回合用量即时回显：流式气泡的 meta 初始只有「Agent」，
       回合落库后服务端已把 token 估算写进末条助手消息——
       拉最近历史补一次 meta，不必整会话重载 */
    AgentChatApp.prototype._patchLastTurnUsage = function () {
        var self = this;
        const sid = parseInt(this.sessionId, 10) || 0;
        if (!sid) return;
        // 用户已切走回合会话：当前视图的末条消息不属于本回合，跳过用量回显
        var bound = parseInt(this._turnSid || this._turnOriginSid, 10) || 0;
        if (bound && sid !== bound) return;
        apiGet(this.apiBase + '/history?session_id=' + sid + '&limit=50').then(function (res) {
            const list = (res && res.data && res.data.messages) || [];
            // 水位对齐：本回合已落库的消息登记 _pollAppendIds 并推进 _lastMsgId，
            // 否则下一次 poll(after_id) 会把它们当新消息重复追加
            let maxId = self._lastMsgId || 0;
            // R344 实机修复：回合中异步投递的 system 消息（choice_question 选择卡/
            // choice_timeout_note 结果行等）流式从不渲染——若仅登记水位，卡片永不可见
            // （poll 因 _pollAppendIds 跳过）。在登记前先补渲染这些「流外消息」。
            list.forEach(function (m) {
                const mid = parseInt(m.message_id || 0, 10) || 0;
                if (mid <= 0) return;
                if (String(m.role || '') === 'system' && m.meta_json) {
                    let smeta = null;
                    try { smeta = typeof m.meta_json === 'string' ? JSON.parse(m.meta_json) : m.meta_json; } catch (eSm) { smeta = null; }
                    if (smeta && smeta.kind === 'choice_question') {
                        // 去重：同 question_id 已渲染则跳过（appendChoiceCard 内部也有闸）
                        const qid = smeta.question_id || '';
                        const exists = qid && self.$col.querySelector('[data-question-id="' + qid + '"]');
                        if (!exists) self.appendChoiceCard(smeta, { messageId: mid });
                    }
                    // 巡检汇报卡：回合中流外投递——渲染并唤回（用户正在本页也可能在上翻阅读）
                    if (smeta && smeta.kind === 'team_report') {
                        const rExists = self.$col.querySelector('.ac-report[data-message-id="' + mid + '"]');
                        if (!rExists) {
                            smeta._messageId = mid;
                            self.appendTeamReportCard(smeta, { messageId: mid, content: m.content || '' });
                            self.reportAttentionPing(smeta, m.content || '');
                        }
                    }
                }
                self._pollAppendIds = self._pollAppendIds || {};
                self._pollAppendIds[mid] = true;
                if (mid > maxId) maxId = mid;
            });
            if (maxId > (self._lastMsgId || 0)) self._lastMsgId = maxId;
            // BUG-29：流式气泡操作条补挂（失败/取消回合也要跑，故在 lastA 早退之前）
            try { self._backfillMsgActs(list); } catch (e) {}
            let lastA = null;
            for (let i = list.length - 1; i >= 0; i--) {
                const m = list[i];
                if (m.role !== 'assistant') continue;
                if ((parseInt(m.input_tokens, 10) || 0) + (parseInt(m.output_tokens, 10) || 0) > 0) { lastA = m; break; }
            }
            if (!lastA) return;
            // 必须是本回合新产生的消息（message_id > 回合开始水位），
            // 否则失败/取消回合会把上一轮的用量错标到错误气泡上
            const mark = parseInt(self._turnMsgMark || 0, 10);
            if (parseInt(lastA.message_id || 0, 10) <= mark) return;
            // 仅当 DOM 最后一条消息就是助手气泡时回写（mention_reply/事件气泡在其后则跳过）
            const all = self.$col.querySelectorAll('.ac-msg');
            const lastDom = all.length ? all[all.length - 1] : null;
            if (!lastDom || !lastDom.classList.contains('ac-msg-assistant')) return;
            const metaEl = lastDom.querySelector('.ac-msg-meta');
            if (!metaEl) return;
            const txt = (metaEl.textContent || '').trim();
            if (txt.indexOf('↑') >= 0) return;
            metaEl.textContent = (txt ? txt + ' · ' : '') + '↑' + self._fmtTok(lastA.input_tokens) + ' ↓' + self._fmtTok(lastA.output_tokens);
        }).catch(function () {});
    };

    /* 回合状态行(2026-11-27 UX,对标 Claude Code 的 * Thinking/Using X):
       输入框上方常驻一行,实时告知用户 agent 正在干嘛。
       BUG-285（2026-12-02）：首个 token 前 4-10s（上游 prompt processing,
       缓存未命中放大）状态行静态「正在思考…」零变化=慢与卡死不可区分。
       elapsed ticker：相位计时 3s 起追加「 · Ns」后缀，相位切换（新
       agent_status/llm_retry/llm_failover）归零重计，回合结算清表。
       时间感的本质是「活着」信号——秒针在走即系统在干活。 */
    AgentChatApp.prototype._setStatusLine = function (text) {
        var line = document.getElementById('agentStatusLine');
        var txt = document.getElementById('agentStatusText');
        if (!line || !txt) return;
        var base = String(text || '');
        txt.textContent = base;
        line.hidden = !base;
        // ticker 相位管理：每次状态切换归零；无表则建，有表复用
        this._statusBase = base;
        this._statusSince = Date.now();
        if (!base) {
            this._stopStatusTicker();
            return;
        }
        if (this._statusTicker) return; // 表已走，相位已重置即可
        var self = this;
        this._statusTicker = setInterval(function () {
            var t = document.getElementById('agentStatusText');
            var ln = document.getElementById('agentStatusLine');
            if (!t || !ln || ln.hidden || !self._statusBase) { self._stopStatusTicker(); return; }
            var elapsed = Math.floor((Date.now() - (self._statusSince || Date.now())) / 1000);
            if (elapsed < 3) {
                if (t.textContent !== self._statusBase) t.textContent = self._statusBase;
                return;
            }
            var want = self._statusBase + ' · ' + elapsed + 's';
            if (t.textContent !== want) t.textContent = want;
        }, 1000);
    };
    AgentChatApp.prototype._stopStatusTicker = function () {
        if (this._statusTicker) { clearInterval(this._statusTicker); this._statusTicker = 0; }
        this._statusBase = '';
    };
    AgentChatApp.prototype._clearStatusLine = function () {
        this._stopStatusTicker();
        var line = document.getElementById('agentStatusLine');
        var txt = document.getElementById('agentStatusText');
        if (txt) txt.textContent = '';
        if (line) line.hidden = true;
    };

    /* 恢复提示 banner:独立于消息流的顶部条,不会被 @ 弹层(z-index:80)遮挡。
       附「放弃」按钮:用户可主动丢弃僵尸任务,立刻还输入区。 */
    AgentChatApp.prototype._showResumeBanner = function (info) {
        var b = document.getElementById('agentResumeBanner');
        if (!b) return;
        // 带上恢复对象信息：会话 id + 消息摘要，用户知道在恢复什么
        var txt = document.getElementById('agentResumeText');
        if (txt && info) {
            var parts = [];
            if (info.session_id) parts.push('会话 #' + info.session_id);
            if (info.message) parts.push(String(info.message).slice(0, 40));
            if (parts.length) txt.textContent = '恢复进行中的任务（' + parts.join(' · ') + '）…';
        }
        b.hidden = false;
    };
    AgentChatApp.prototype._hideResumeBanner = function () {
        var b = document.getElementById('agentResumeBanner');
        if (b) b.hidden = true;
    };

    /* BUG-242：归档会话打开时主区此前零提示（仅侧栏徽章 title 悬浮可达），
       深链直达/刷新场景用户完全不知会话已归档、发送消息会自动恢复。
       在 composer 上方常驻一条弱化提示，与 _sessionArchived 状态同步。 */
    AgentChatApp.prototype.renderArchivedHint = function () {
        var h = document.getElementById('agentArchHint');
        if (h) h.hidden = !this._sessionArchived;
    };

    AgentChatApp.prototype.tryResumeActiveTask = function () {
        var self = this;
        let raw = null;
        try { raw = sessionStorage.getItem(ACTIVE_TASK_KEY); } catch (e) {}
        if (!raw) return;
        let info = null;
        try { info = JSON.parse(raw); } catch (e) { return; }
        if (!info || !info.task_id || !info.lease_id || !info.stream_channel) {
            try { sessionStorage.removeItem(ACTIVE_TASK_KEY); } catch (e) {}
            return;
        }
        if (info.message) {
            this.appendMessage('user', info.message);
        }
        // 改为顶部 banner(2026-11-27 BUG-PM-03):原 appendMessage 占位气泡
        // 会被 z-index:80 的 @ 弹层/slash 弹层遮挡,用户看不到恢复进度也无法关闭
        this._showResumeBanner(info);
        var abandonBtn = document.getElementById('agentResumeAbandon');
        if (abandonBtn && !abandonBtn.__bound) {
            abandonBtn.__bound = true;
            abandonBtn.addEventListener('click', function () {
                // 放弃恢复:取消流、清 sessionStorage、隐藏 banner、结算回合
                try {
                    if (self.activeStream && typeof self.activeStream.cancel === 'function') {
                        self.activeStream.cancel('user_abandoned');
                    }
                } catch (e) {}
                try { sessionStorage.removeItem(ACTIVE_TASK_KEY); } catch (e) {}
                self._hideResumeBanner();
                self._resumeSessionId = 0;
                if (self.sending) self.finishTurn({});
            });
        }
        this._resumeSessionId = parseInt(info.session_id, 10) || 0;
        getRuntimeApi().then(function (api) {
            self.bindStream(api, {
                task_id: info.task_id,
                lease_id: info.lease_id,
                stream_channel: info.stream_channel,
            });
        }).catch(function () {
            try { sessionStorage.removeItem(ACTIVE_TASK_KEY); } catch (e) {}
            self._hideResumeBanner();
        });
    };

    window.AgentChatModule = {
        mount: function (root) {
            if (!root || root.__agentChatMounted) return root.__agentChatApp || null;
            root.__agentChatMounted = true;
            root.__agentChatApp = new AgentChatApp(root);
            return root.__agentChatApp;
        },
    };

    function boot() {
        document.querySelectorAll('[data-weline-load~="agentChat"]').forEach(function (el) {
            window.AgentChatModule.mount(el);
        });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
