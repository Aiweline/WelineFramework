/* Weline AI 建站工作台 · 模型选择器
 * 交互逐项对齐 OPS 7899 模型菜单：
 *   供应商下拉 + 模型按钮 → 下拉菜单（顶部搜索 / 模型族·供应商 tabs / hover 级联树 /
 *   ≥10 项层级内嵌搜索 / 计数 + 旋转箭头）。
 * 依赖：window.SiteBuilderModelPicker.init(container, options)
 * options: {
 *   loadOptions(): Promise<{success,available,suppliers,current,message?}>,
 *   value?: string,             // 初始 model_code，'' = 跟随系统默认
 *   onChange?: fn(code, meta),  // code '' = 默认；meta=null 时为默认项
 *   storageKey?: string,        // 可选：localStorage 持久化所选 model_code
 *   labels?: {...覆盖文案},
 *   onReady?: fn(instance)
 * }
 * instance: { getValue(), setValue(code,silent), refresh(), destroy() }
 */
(function () {
    'use strict';

    var VIEW_STORAGE_KEY = 'weline.sbm.view';
    var SUP_MAP_SUFFIX = '.supmap';

    var DEFAULT_LABELS = {
        supplier: '供应商',
        model: '模型',
        auto: '默认（跟随系统配置）',
        autoDesc: '由场景绑定与系统默认模型决定',
        search: '搜索模型…',
        family: '模型族',
        vendor: '供应商',
        refresh: '刷新模型列表',
        empty: '暂无可用模型',
        unavailable: '模型目录不可用',
        defaultBadge: '默认'
    };

    /* ================= 7899 同款：模型族判定 ================= */
    var FAMILY_LABEL = {
        gpt: 'OpenAI GPT', chatgpt: 'OpenAI GPT',
        o1: 'OpenAI o 系列', o3: 'OpenAI o 系列', o4: 'OpenAI o 系列',
        claude: 'Claude', gemini: 'Gemini', deepseek: 'DeepSeek',
        qwen: 'Qwen', qwq: 'QwQ', llama: 'Llama',
        mistral: 'Mistral', mixtral: 'Mistral', codestral: 'Mistral',
        grok: 'Grok', command: 'Command', phi: 'Phi',
        glm: 'GLM', chatglm: 'GLM', kimi: 'Kimi', minimax: 'MiniMax', abab: 'MiniMax',
        doubao: '豆包', ernie: '文心 ERNIE', hunyuan: '混元', step: '阶跃星辰',
        yi: 'Yi', solar: 'Solar', nova: 'Nova', jamba: 'Jamba',
        whisper: 'Whisper', embed: 'Embedding', embedding: 'Embedding', rerank: 'Rerank',
        dall: '图像生成', flux: '图像生成', seedream: '图像生成', imagen: '图像生成',
        stable: '图像生成', sdxl: '图像生成',
        seedance: '视频生成', sora: '视频生成', runway: '视频生成', pika: '视频生成',
        kling: '视频生成', hailuo: '视频生成', wan: '视频生成', vidu: '视频生成'
    };
    var FAMILY_RANK = [
        'gpt', 'chatgpt', 'o1', 'o3', 'o4', 'claude', 'gemini', 'deepseek',
        'qwen', 'qwq', 'llama', 'mistral', 'mixtral', 'codestral', 'grok',
        'command', 'phi', 'glm', 'chatglm', 'kimi', 'minimax', 'abab',
        'doubao', 'ernie', 'hunyuan', 'step', 'yi', 'solar', 'nova', 'jamba',
        'whisper', 'embed', 'embedding', 'rerank',
        'dall', 'flux', 'seedream', 'imagen', 'stable', 'sdxl',
        'seedance', 'sora', 'runway', 'pika', 'kling', 'hailuo', 'wan', 'vidu'
    ];

    function modelFamily(name) {
        var low = String(name || '').toLowerCase();
        var toks = low.split(/[^a-z0-9]+/).filter(Boolean);
        for (var i = 0; i < toks.length; i++) {
            var t = toks[i];
            if (FAMILY_LABEL[t]) {
                var rankKey = (t === 'o3' || t === 'o4') ? 'o1' : t;
                return { label: FAMILY_LABEL[t], rank: FAMILY_RANK.indexOf(rankKey), tok: t };
            }
        }
        return { label: '其他', rank: FAMILY_RANK.length, tok: '' };
    }

    function modelVariant(name, tok) {
        if (!tok) {
            return '';
        }
        var low = String(name || '').toLowerCase();
        var i = low.indexOf(tok);
        var rest = i >= 0 ? low.slice(i + tok.length) : '';
        rest = rest.replace(/^[^a-z0-9]+/, '');
        rest = rest.replace(/[-_.]?\d{8}.*$/, '');
        rest = rest.replace(/[-_.]?\d{4}[-_.]\d{2}[-_.]\d{2}.*$/, '');
        rest = rest.replace(/^[-_.]+|[-_.]+$/g, '');
        return rest;
    }

    /* 供应商视图：先按 id 前缀判定，再按词元推断厂商，最后退回模型族归属 */
    var VENDOR_ALIAS = {
        openai: 'OpenAI', chatgpt: 'OpenAI', gpt: 'OpenAI', o1: 'OpenAI', o3: 'OpenAI',
        o4: 'OpenAI', whisper: 'OpenAI', dall: 'OpenAI', sora: 'OpenAI',
        anthropic: 'Anthropic', claude: 'Anthropic',
        google: 'Google', gemini: 'Google', gemma: 'Google', imagen: 'Google',
        meta: 'Meta', 'meta-llama': 'Meta', llama: 'Meta',
        mistral: 'Mistral', mistralai: 'Mistral', mixtral: 'Mistral',
        codestral: 'Mistral', pixtral: 'Mistral', ministral: 'Mistral',
        deepseek: 'DeepSeek',
        alibaba: '阿里', qwen: '阿里', qwq: '阿里', wan: '阿里', tongyi: '阿里',
        xai: 'xAI', grok: 'xAI',
        cohere: 'Cohere', command: 'Cohere',
        microsoft: 'Microsoft', phi: 'Microsoft',
        zhipu: '智谱', glm: '智谱', chatglm: '智谱', cogvideo: '智谱',
        moonshot: '月之暗面', kimi: '月之暗面',
        minimax: 'MiniMax', abab: 'MiniMax', hailuo: 'MiniMax',
        bytedance: '字节', doubao: '字节', seedream: '字节', seedance: '字节',
        baidu: '百度', ernie: '百度',
        tencent: '腾讯', hunyuan: '腾讯',
        stepfun: '阶跃星辰', step: '阶跃星辰',
        yi: '零一万物', '01ai': '零一万物',
        upstage: 'Upstage', solar: 'Upstage',
        amazon: 'Amazon', nova: 'Amazon',
        ai21: 'AI21', jamba: 'AI21',
        'black-forest': 'Black Forest', 'black-forest-labs': 'Black Forest', flux: 'Black Forest',
        stabilityai: 'Stability AI', stable: 'Stability AI', sdxl: 'Stability AI',
        runway: 'Runway', pika: 'Pika', vidu: '生数', kling: '快手',
        nvidia: 'NVIDIA', nemotron: 'NVIDIA',
        baai: 'BAAI', bge: 'BAAI', internlm: '书生·浦语',
        perplexity: 'Perplexity', together: 'Together', fireworks: 'FireWorks',
        groq: 'Groq', cerebras: 'Cerebras'
    };
    var GENERIC_SEG = { accounts: 1, model: 1, models: 1, api: 1, v1: 1, hf: 1, huggingface: 1, endpoint: 1, endpoints: 1 };
    var FAMILY_VENDOR = {
        'OpenAI GPT': 'OpenAI', 'OpenAI o 系列': 'OpenAI', 'Claude': 'Anthropic',
        'Gemini': 'Google', 'DeepSeek': 'DeepSeek', 'Qwen': '阿里', 'QwQ': '阿里',
        'Llama': 'Meta', 'Mistral': 'Mistral', 'Grok': 'xAI', 'Command': 'Cohere',
        'Phi': 'Microsoft', 'GLM': '智谱', 'Kimi': '月之暗面', 'MiniMax': 'MiniMax',
        '豆包': '字节', '文心 ERNIE': '百度', '混元': '腾讯', '阶跃星辰': '阶跃星辰',
        'Yi': '零一万物', 'Solar': 'Upstage', 'Nova': 'Amazon', 'Jamba': 'AI21',
        'Whisper': 'OpenAI'
    };

    function modelVendor(name) {
        var low = String(name || '').toLowerCase();
        var segs = low.split(/[\/:]+/).filter(Boolean);
        if (segs.length > 1) {
            for (var i = 0; i < segs.length - 1; i++) {
                var s = segs[i];
                if (GENERIC_SEG[s]) {
                    continue;
                }
                if (VENDOR_ALIAS[s]) {
                    return VENDOR_ALIAS[s];
                }
                return s.split(/[-_]+/).map(function (w) {
                    return w ? w.charAt(0).toUpperCase() + w.slice(1) : w;
                }).join(' ');
            }
        }
        var toks = low.split(/[^a-z0-9]+/).filter(Boolean);
        for (var j = 0; j < toks.length; j++) {
            if (VENDOR_ALIAS[toks[j]]) {
                return VENDOR_ALIAS[toks[j]];
            }
        }
        return FAMILY_VENDOR[modelFamily(low).label] || '其他';
    }

    var LEVEL_SEARCH_MIN = 10;   // 某层展开项 ≥10 时该层内嵌搜索框
    var _nid = 0;
    var _nodeMap = new Map();    // nid -> 节点（层级搜索定位用）

    function ensureNid(node) {
        if (node.nid == null) {
            node.nid = ++_nid;
            _nodeMap.set(node.nid, node);
        }
        return node.nid;
    }

    function esc(s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined && text !== null) {
            node.textContent = String(text);
        }
        return node;
    }

    function readStorage(key) {
        try {
            return key ? window.localStorage.getItem(key) : null;
        } catch (_) {
            return null;
        }
    }

    function writeStorage(key, value) {
        try {
            if (!key) {
                return;
            }
            if (value === null || value === undefined || value === '') {
                window.localStorage.removeItem(key);
            } else {
                window.localStorage.setItem(key, String(value));
            }
        } catch (_) {
        }
    }

    function readJsonStorage(key) {
        var raw = readStorage(key);
        if (!raw) {
            return null;
        }
        try {
            var v = JSON.parse(raw);
            return v && typeof v === 'object' ? v : null;
        } catch (_) {
            return null;
        }
    }

    function writeJsonStorage(key, obj) {
        try {
            if (!key) {
                return;
            }
            window.localStorage.setItem(key, JSON.stringify(obj || {}));
        } catch (_) {
        }
    }

    function readViewPref() {
        var v = readStorage(VIEW_STORAGE_KEY);
        if (v === 'vendor' || v === 'channel') {
            return 'vendor';
        }
        return 'family';
    }

    /* 模型判定串：优先 code（规范模型 id），code 无法归族时退回 name */
    function modelHaystack(m) {
        var code = String((m && m.code) || '');
        var name = String((m && m.name) || '');
        var f = modelFamily(code);
        if (f.label === '其他' && name && name !== code) {
            var f2 = modelFamily(name);
            if (f2.label !== '其他') {
                return { f: f2, hay: name };
            }
        }
        return { f: f, hay: code };
    }

    function modelLabel(m) {
        return String((m && (m.name || m.code)) || '');
    }

    function modelSortKey(m) {
        return String((m && m.code) || '').toLowerCase();
    }

    function byModelKey(a, b) {
        var ka = modelSortKey(a);
        var kb = modelSortKey(b);
        return ka < kb ? -1 : (ka > kb ? 1 : 0);
    }

    function familyNodes(models) {
        var fams = new Map();
        for (var i = 0; i < models.length; i++) {
            var m = models[i];
            var h = modelHaystack(m);
            var f = h.f;
            if (!fams.has(f.label)) {
                fams.set(f.label, { label: f.label, rank: f.rank, vars: new Map(), total: 0 });
            }
            var fam = fams.get(f.label);
            fam.total++;
            var v = modelVariant(h.hay, f.tok) || '默认';
            if (!fam.vars.has(v)) {
                fam.vars.set(v, []);
            }
            fam.vars.get(v).push(m);
        }
        var out = [];
        fams.forEach(function (fam) {
            var variants = Array.from(fam.vars.entries()).sort(function (a, b) {
                return a[0].localeCompare(b[0]);
            });
            var children;
            if (fam.total <= 6 || fam.vars.size <= 1) {
                var flat = [];
                variants.forEach(function (en) { flat = flat.concat(en[1]); });
                flat.sort(byModelKey);
                children = flat.map(function (mm) { return { model: mm }; });
            } else {
                children = variants.map(function (en) {
                    var arr = en[1].slice().sort(byModelKey);
                    return {
                        label: en[0], count: arr.length,
                        children: arr.map(function (mm) { return { model: mm }; })
                    };
                });
            }
            out.push({ label: fam.label, count: fam.total, rank: fam.rank, children: children });
        });
        return out.sort(function (a, b) {
            return a.rank - b.rank || a.label.localeCompare(b.label);
        });
    }

    function vendorNodes(models) {
        var map = new Map();
        for (var i = 0; i < models.length; i++) {
            var m = models[i];
            var v = modelVendor(modelHaystack(m).hay);
            if (!map.has(v)) {
                map.set(v, []);
            }
            map.get(v).push(m);
        }
        var out = [];
        map.forEach(function (arr, label) {
            var fams = familyNodes(arr);
            out.push({
                label: label, count: arr.length,
                children: fams.length === 1 ? fams[0].children : fams
            });
        });
        return out.sort(function (a, b) {
            return b.count - a.count || a.label.localeCompare(b.label);
        });
    }

    /* 层级搜索：在某节点的直接子级里按关键字过滤（组节点按整棵子树匹配） */
    function filterNode(node, q) {
        if (node.model !== undefined) {
            var m = node.model;
            var hay = (String(m.code || '') + ' ' + String(m.name || '')).toLowerCase();
            return hay.indexOf(q) >= 0 ? node : null;
        }
        if (node.label.toLowerCase().indexOf(q) >= 0) {
            return { label: node.label, count: node.count, children: node.children };
        }
        var kids = [];
        for (var i = 0; i < node.children.length; i++) {
            var f = filterNode(node.children[i], q);
            if (f) {
                kids.push(f);
            }
        }
        return kids.length ? { label: node.label, count: kids.length, children: kids } : null;
    }

    /* ================= Picker ================= */

    function Picker(container, options) {
        this.container = container;
        this.options = options || {};
        this.labels = {};
        for (var k in DEFAULT_LABELS) {
            this.labels[k] = DEFAULT_LABELS[k];
        }
        var custom = this.options.labels || {};
        for (var ck in custom) {
            if (Object.prototype.hasOwnProperty.call(custom, ck)) {
                this.labels[ck] = custom[ck];
            }
        }
        this.catalog = { available: false, suppliers: [], current: null };
        this.value = '';
        this.supplier = '';
        this.view = readViewPref();
        this.query = '';
        this.open = false;
        this.loading = false;
        this._destroyed = false;
        this._onDocClick = null;
        this._onKeydown = null;
        this._onWinScroll = null;
        this._onWinResize = null;
        this._buildDom();
        this._bindEvents();
    }

    Picker.prototype._buildDom = function () {
        var self = this;
        var root = el('div', 'sbm');
        root.setAttribute('data-sbm', '1');

        var supplierField = el('div', 'sbm-field');
        supplierField.appendChild(el('span', 'sbm-tag', this.labels.supplier));
        this.supplierSelect = document.createElement('select');
        this.supplierSelect.className = 'sbm-supplier';
        supplierField.appendChild(this.supplierSelect);

        var modelField = el('div', 'sbm-field sbm-model-field');
        modelField.appendChild(el('span', 'sbm-tag', this.labels.model));
        var row = el('div', 'sbm-model-row');
        var picker = el('div', 'sbm-picker');
        this.button = document.createElement('button');
        this.button.type = 'button';
        this.button.className = 'sbm-btn';
        this.buttonText = el('span', 'sbm-btn-text');
        var caret = el('span', 'sbm-caret', '▾');
        this.button.appendChild(this.buttonText);
        this.button.appendChild(caret);

        this.menu = el('div', 'sbm-menu');
        this.menu.hidden = true;
        var searchWrap = el('div', 'mm-search');
        this.searchInput = document.createElement('input');
        this.searchInput.type = 'search';
        this.searchInput.placeholder = this.labels.search;
        this.searchInput.setAttribute('autocomplete', 'off');
        searchWrap.appendChild(this.searchInput);
        var tabs = el('div', 'mm-tabs');
        this.familyBtn = document.createElement('button');
        this.familyBtn.type = 'button';
        this.familyBtn.className = 'mm-tab';
        this.familyBtn.setAttribute('data-view', 'family');
        this.familyBtn.textContent = this.labels.family;
        this.vendorBtn = document.createElement('button');
        this.vendorBtn.type = 'button';
        this.vendorBtn.className = 'mm-tab';
        this.vendorBtn.setAttribute('data-view', 'vendor');
        this.vendorBtn.textContent = this.labels.vendor;
        tabs.appendChild(this.familyBtn);
        tabs.appendChild(this.vendorBtn);
        this.treeEl = el('div', 'mm-tree');
        this.menu.appendChild(searchWrap);
        this.menu.appendChild(tabs);
        this.menu.appendChild(this.treeEl);

        picker.appendChild(this.button);
        // 菜单延迟挂到 body（_openMenu）：fixed + 顶层 z-index 才能彻底逃出
        // 祖先层叠上下文/包含块（吸顶顶栏、cookie 横幅等 z-9999 层）。

        this.refreshBtn = document.createElement('button');
        this.refreshBtn.type = 'button';
        this.refreshBtn.className = 'sbm-refresh-btn';
        this.refreshBtn.title = this.labels.refresh;
        this.refreshBtn.setAttribute('aria-label', this.labels.refresh);
        this.refreshBtn.innerHTML =
            '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" ' +
            'stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 1 1-2.64-6.36M21 3v6h-6"/></svg>';

        row.appendChild(picker);
        row.appendChild(this.refreshBtn);
        modelField.appendChild(row);

        root.appendChild(supplierField);
        root.appendChild(modelField);
        this.container.appendChild(root);
        this.root = root;
    };

    Picker.prototype._bindEvents = function () {
        var self = this;
        this.supplierSelect.addEventListener('change', function () {
            self.supplier = self.supplierSelect.value || '';
            self._onSupplierChange();
        });
        this.button.addEventListener('click', function (ev) {
            ev.stopPropagation();
            self._toggleMenu();
        });
        this.searchInput.addEventListener('input', function () {
            self.query = String(self.searchInput.value || '').trim();
            self._renderMenu();
            self._positionMenu();
        });
        this.familyBtn.addEventListener('click', function () {
            self._setView('family');
        });
        this.vendorBtn.addEventListener('click', function () {
            self._setView('vendor');
        });
        // 层级搜索（事件委托：.mm-lvl-search）
        this.treeEl.addEventListener('input', function (e) {
            var inp = e.target && e.target.closest ? e.target.closest('.mm-lvl-search') : null;
            if (!inp) {
                return;
            }
            var node = _nodeMap.get(+inp.getAttribute('data-nid'));
            var res = inp.parentElement ? inp.parentElement.querySelector(':scope > .mm-lvl-results') : null;
            if (!node || !res) {
                return;
            }
            var q = String(inp.value || '').trim().toLowerCase();
            if (!q) {
                res.innerHTML = node.children.map(function (c) { return self._nodeHtml(c); }).join('');
                return;
            }
            var hits = node.children.map(function (c) { return filterNode(c, q); }).filter(Boolean);
            res.innerHTML = hits.length
                ? hits.map(function (c) { return self._nodeHtml(c); }).join('')
                : '<div class="mm-empty">此级内无匹配</div>';
        });
        // 树节点点击（事件委托：叶子选择 / 组节点 pin）
        this.treeEl.addEventListener('click', function (e) {
            var t = e.target;
            var leaf = t && t.closest ? t.closest('.mm-item.leaf') : null;
            if (leaf) {
                if (leaf.hasAttribute('data-auto')) {
                    self._selectAuto();
                } else {
                    self._selectByCode(leaf.getAttribute('data-model'));
                }
                return;
            }
            var item = t && t.closest ? t.closest('.mm-item.has-kids') : null;
            if (item && item.parentElement) {
                item.parentElement.classList.toggle('pin');
                self._positionMenu();
            }
        });
        this.refreshBtn.addEventListener('click', function (ev) {
            ev.stopPropagation();
            self.refresh();
        });
        this._onDocClick = function (ev) {
            var inMenu = self.menu && self.menu.contains(ev.target);
            if (!inMenu && (!self.root || !self.root.contains(ev.target))) {
                self._closeMenu();
            }
        };
        this._onKeydown = function (ev) {
            if (ev.key === 'Escape') {
                self._closeMenu();
            }
        };
        // fixed 菜单需跟随按钮位置：窗口滚动（捕获阶段覆盖内部滚动容器）与缩放时重定位
        this._onWinScroll = function () {
            self._positionMenu();
        };
        this._onWinResize = function () {
            self._positionMenu();
        };
        document.addEventListener('click', this._onDocClick);
        document.addEventListener('keydown', this._onKeydown);
        window.addEventListener('scroll', this._onWinScroll, true);
        window.addEventListener('resize', this._onWinResize);
    };

    Picker.prototype._setView = function (view) {
        this.view = view === 'vendor' ? 'vendor' : 'family';
        writeStorage(VIEW_STORAGE_KEY, this.view);
        this._renderMenu();
        this._positionMenu();
    };

    Picker.prototype._toggleMenu = function () {
        if (this.open) {
            this._closeMenu();
        } else {
            this._openMenu();
        }
    };

    Picker.prototype._openMenu = function () {
        if (this.menu && this.menu.parentNode !== document.body) {
            document.body.appendChild(this.menu);
        }
        this.menu.hidden = false;
        this.open = true;
        this.button.setAttribute('aria-expanded', 'true');
        this.query = '';
        this.searchInput.value = '';
        this._renderMenu();
        this._positionMenu();
        try {
            this.searchInput.focus();
        } catch (_) {
        }
    };

    Picker.prototype._closeMenu = function () {
        this.menu.hidden = true;
        this.open = false;
        this.button.setAttribute('aria-expanded', 'false');
    };

    /* 菜单使用 position:fixed 挂视口坐标：逃逸 .w-card{overflow:clip} 与
       吸顶顶栏的层叠/裁剪，位置由按钮 rect 实时计算，空间不足时上翻。 */
    Picker.prototype._positionMenu = function () {
        if (!this.open || !this.menu || this.menu.hidden || !this.button) {
            return;
        }
        var btn = this.button.getBoundingClientRect();
        var vw = window.innerWidth || document.documentElement.clientWidth;
        var vh = window.innerHeight || document.documentElement.clientHeight;
        var w = Math.min(Math.max(300, Math.round(btn.width || 0)), 560, Math.max(240, vw - 24));
        var mh = this.menu.offsetHeight || 0;
        var left = btn.left;
        if (left + w > vw - 12) {
            left = Math.max(12, vw - 12 - w);
        }
        var top = btn.bottom + 6;
        if (top + mh > vh - 12) {
            var up = btn.top - mh - 6;
            top = up >= 12 ? up : Math.max(12, vh - 12 - mh);
        }
        this.menu.style.top = Math.round(top) + 'px';
        this.menu.style.left = Math.round(left) + 'px';
        this.menu.style.width = w + 'px';
        // 树区限高到视口剩余空间：hover/pin 展开会把内容撑高，
        // 不封顶则叶子会被挤出视口（fixed 菜单无法被 scrollIntoView 营救）。
        if (this.treeEl) {
            var chrome = this.menu.offsetHeight - this.treeEl.offsetHeight;
            var avail = vh - top - 12;
            var cap = Math.min(380, Math.max(80, Math.round(avail - chrome)));
            this.treeEl.style.maxHeight = cap + 'px';
        }
    };

    Picker.prototype._modelsForSupplier = function () {
        var suppliers = this.catalog.suppliers || [];
        for (var i = 0; i < suppliers.length; i++) {
            if ((suppliers[i].code || '') === this.supplier) {
                return Array.isArray(suppliers[i].models) ? suppliers[i].models : [];
            }
        }
        return suppliers.length ? (Array.isArray(suppliers[0].models) ? suppliers[0].models : []) : [];
    };

    /* ================= 菜单渲染（7899 renderModelMenu 移植） ================= */

    Picker.prototype._leafHtml = function (m) {
        var isAuto = !!(m && m.__auto);
        var code = isAuto ? '' : String((m && m.code) || '');
        var sel = isAuto ? this.value === '' : (code !== '' && code === this.value);
        var name = isAuto ? this.labels.auto : modelLabel(m);
        var title = isAuto ? this.labels.autoDesc : code;
        return '<div class="mm-item leaf' + (sel ? ' sel' : '') + (isAuto ? ' mm-auto' : '') + '"' +
            (isAuto ? ' data-auto="1"' : ' data-model="' + esc(code) + '"') + '>' +
            '<span class="tick">' + (sel ? '✓' : '') + '</span>' +
            '<span class="mname" title="' + esc(title) + '">' + esc(name) + '</span>' +
            (!isAuto && m && m.is_default ? '<span class="mm-tag">' + esc(this.labels.defaultBadge) + '</span>' : '') +
            '</div>';
    };

    Picker.prototype._autoLeafHtml = function () {
        return this._leafHtml({ __auto: true });
    };

    Picker.prototype._nodeHtml = function (node) {
        if (node.model !== undefined) {
            return this._leafHtml(node.model);
        }
        var nid = ensureNid(node);
        var self = this;
        var inner = node.children.map(function (c) { return self._nodeHtml(c); }).join('');
        return '<div class="mm-node">' +
            '<div class="mm-item has-kids">' +
            '<span class="mname">' + esc(node.label) + '</span>' +
            '<span class="cnt">' + node.count + '</span>' +
            '<span class="tw">›</span></div>' +
            '<div class="mm-children" data-nid="' + nid + '">' +
            (node.children.length >= LEVEL_SEARCH_MIN
                ? '<input class="mm-lvl-search" data-nid="' + nid + '" placeholder="搜索此级 ' + node.children.length + ' 项…" autocomplete="off">'
                : '') +
            '<div class="mm-lvl-results" data-nid="' + nid + '">' + inner + '</div>' +
            '</div></div>';
    };

    Picker.prototype._renderMenu = function () {
        var tree = this.treeEl;
        if (!tree) {
            return;
        }
        _nid = 0;
        _nodeMap.clear();
        this.familyBtn.classList.toggle('on', this.view === 'family');
        this.vendorBtn.classList.toggle('on', this.view === 'vendor');

        var autoHtml = this._autoLeafHtml();
        var q = this.query.toLowerCase();
        var models = this._modelsForSupplier();

        if (q) {
            var hits = models.filter(function (m) {
                var hay = (String(m.code || '') + ' ' + String(m.name || '')).toLowerCase();
                return hay.indexOf(q) >= 0;
            });
            tree.innerHTML = autoHtml + (hits.length
                ? hits.map(function (m) { return this._leafHtml(m); }, this).join('')
                : '<div class="mm-empty">没有匹配「' + esc(q) + '」的模型</div>');
            return;
        }
        if (!this.catalog.available) {
            tree.innerHTML = autoHtml + '<div class="mm-empty">' + esc(this.labels.unavailable) + '</div>';
            return;
        }
        if (!models.length) {
            tree.innerHTML = autoHtml + '<div class="mm-empty">' + esc(this.labels.empty) + '</div>';
            return;
        }
        var nodes = this.view === 'vendor' ? vendorNodes(models) : familyNodes(models);
        var root = { children: nodes };
        var rootNid = ensureNid(root);
        var self = this;
        tree.innerHTML = autoHtml +
            (nodes.length >= LEVEL_SEARCH_MIN
                ? '<input class="mm-lvl-search" data-nid="' + rootNid + '" placeholder="搜索 ' + nodes.length + ' 个分组…" autocomplete="off">'
                : '') +
            '<div class="mm-lvl-results" data-nid="' + rootNid + '">' +
            nodes.map(function (n) { return self._nodeHtml(n); }).join('') +
            '</div>';
    };

    /* ================= 选择与持久化 ================= */

    Picker.prototype._supMapKey = function () {
        return this.options.storageKey ? this.options.storageKey + SUP_MAP_SUFFIX : 'weline.sbm.supmap';
    };

    Picker.prototype._loadSupMap = function () {
        return readJsonStorage(this._supMapKey()) || {};
    };

    Picker.prototype._saveSupMap = function (map) {
        writeJsonStorage(this._supMapKey(), map);
    };

    Picker.prototype._rememberSupplierModel = function (code) {
        var key = this._supMapKey();
        if (!key || this.supplier === '') {
            return;
        }
        var map = this._loadSupMap();
        map[this.supplier] = code || '';
        this._saveSupMap(map);
    };

    Picker.prototype._onSupplierChange = function () {
        // 7899 行为：切换供应商后恢复该供应商上次所选模型，否则回到默认
        var models = this._modelsForSupplier();
        var map = this._loadSupMap();
        var saved = Object.prototype.hasOwnProperty.call(map, this.supplier) ? map[this.supplier] : '';
        var code = '';
        if (saved) {
            for (var i = 0; i < models.length; i++) {
                if (String(models[i].code || '') === saved) {
                    code = saved;
                    break;
                }
            }
        }
        this.setValue(code, false);
        this._renderMenu();
        this._positionMenu();
    };

    Picker.prototype._selectByCode = function (code) {
        var models = this._modelsForSupplier();
        for (var i = 0; i < models.length; i++) {
            if (String(models[i].code || '') === String(code || '')) {
                this._select(models[i]);
                return;
            }
        }
        this.setValue(String(code || ''), true);
        this._closeMenu();
    };

    Picker.prototype._select = function (model) {
        var code = model ? String(model.code || '') : '';
        var meta = model
            ? {
                code: code,
                name: modelLabel(model),
                supplier: this.supplier,
                is_default: !!model.is_default
            }
            : null;
        this.setValue(code, true);
        this._closeMenu();
        if (typeof this.options.onChange === 'function') {
            try {
                this.options.onChange(code, meta);
            } catch (_) {
            }
        }
    };

    Picker.prototype._selectAuto = function () {
        this.setValue('', true);
        this._closeMenu();
        if (typeof this.options.onChange === 'function') {
            try {
                this.options.onChange('', null);
            } catch (_) {
            }
        }
    };

    /* ================= 公开 API ================= */

    Picker.prototype._findModel = function (code) {
        var suppliers = this.catalog.suppliers || [];
        for (var i = 0; i < suppliers.length; i++) {
            var models = suppliers[i].models || [];
            for (var j = 0; j < models.length; j++) {
                if (models[j].code === code) {
                    return models[j];
                }
            }
        }
        return null;
    };

    Picker.prototype._supplierOfModel = function (code) {
        var suppliers = this.catalog.suppliers || [];
        for (var i = 0; i < suppliers.length; i++) {
            var models = suppliers[i].models || [];
            for (var j = 0; j < models.length; j++) {
                if (models[j].code === code) {
                    return suppliers[i].code || '';
                }
            }
        }
        return '';
    };

    Picker.prototype._updateButtonLabel = function () {
        var text = this.labels.auto;
        var isAuto = true;
        if (this.value !== '') {
            var found = this._findModel(this.value);
            text = found ? modelLabel(found) : this.value;
            isAuto = false;
        }
        this.buttonText.textContent = text;
        this.buttonText.classList.toggle('is-auto', isAuto);
        this.button.title = text;
    };

    Picker.prototype._applyCatalog = function (data) {
        var suppliers = data && Array.isArray(data.suppliers) ? data.suppliers : [];
        this.catalog = {
            available: !!(data && data.available),
            suppliers: suppliers,
            current: data && data.current ? data.current : null
        };
        this.root.setAttribute('data-sbm-available', this.catalog.available ? '1' : '0');

        // 供应商下拉
        var prevSupplier = this.supplier;
        this.supplierSelect.innerHTML = '';
        if (!suppliers.length) {
            var opt = document.createElement('option');
            opt.value = '';
            opt.textContent = this.catalog.available ? this.labels.empty : this.labels.unavailable;
            this.supplierSelect.appendChild(opt);
            this.supplierSelect.disabled = true;
        } else {
            this.supplierSelect.disabled = false;
            for (var i = 0; i < suppliers.length; i++) {
                var o = document.createElement('option');
                o.value = suppliers[i].code || '';
                o.textContent = suppliers[i].label || suppliers[i].code || '';
                this.supplierSelect.appendChild(o);
            }
        }
        // 供应商选择：优先当前模型所属供应商，其次沿用原选择/第一个
        var targetSupplier = '';
        if (this.value !== '') {
            targetSupplier = this._supplierOfModel(this.value);
        }
        if (targetSupplier === '' && prevSupplier !== '' && suppliers.some(function (s) { return (s.code || '') === prevSupplier; })) {
            targetSupplier = prevSupplier;
        }
        if (targetSupplier === '' && suppliers.length) {
            targetSupplier = suppliers[0].code || '';
        }
        this.supplier = targetSupplier;
        this.supplierSelect.value = this.supplier;

        // 外部传入的 current（工作区会话 scope）优先于本地记忆
        if (this.catalog.current && this.catalog.current.code && this.value === '') {
            this.value = String(this.catalog.current.code);
        }
        this._updateButtonLabel();
        this._renderMenu();
    };

    Picker.prototype.refresh = function () {
        var self = this;
        if (this.loading || typeof this.options.loadOptions !== 'function') {
            return;
        }
        this.loading = true;
        this.refreshBtn.disabled = true;
        Promise.resolve()
            .then(function () {
                return self.options.loadOptions();
            })
            .then(function (data) {
                self._applyCatalog(data || {});
            })
            .catch(function () {
                self.catalog = { available: false, suppliers: [], current: null };
                self._renderMenu();
            })
            .finally(function () {
                self.loading = false;
                self.refreshBtn.disabled = false;
            });
    };

    Picker.prototype.init = function (initialValue) {
        var stored = readStorage(this.options.storageKey);
        var seed = initialValue !== undefined && initialValue !== null
            ? String(initialValue)
            : (stored !== null && stored !== '' ? stored : '');
        if (seed !== '') {
            this.value = seed;
        }
        this._updateButtonLabel();
        this.refresh();
        if (typeof this.options.onReady === 'function') {
            try {
                this.options.onReady(this);
            } catch (_) {
            }
        }
        return this;
    };

    Picker.prototype.getValue = function () {
        return this.value || '';
    };

    Picker.prototype.setValue = function (code, silent) {
        var normalized = code === null || code === undefined ? '' : String(code);
        var changed = normalized !== this.value;
        this.value = normalized;
        writeStorage(this.options.storageKey, normalized);
        this._rememberSupplierModel(normalized);
        this._updateButtonLabel();
        if (this.open) {
            this._renderMenu();
            this._positionMenu();
        }
        if (changed && !silent && typeof this.options.onChange === 'function') {
            var meta = normalized !== '' ? this._findModel(normalized) : null;
            try {
                this.options.onChange(normalized, meta);
            } catch (_) {
            }
        }
    };

    Picker.prototype.destroy = function () {
        if (this._destroyed) {
            return;
        }
        this._destroyed = true;
        if (this._onDocClick) {
            document.removeEventListener('click', this._onDocClick);
        }
        if (this._onKeydown) {
            document.removeEventListener('keydown', this._onKeydown);
        }
        if (this._onWinScroll) {
            window.removeEventListener('scroll', this._onWinScroll, true);
        }
        if (this._onWinResize) {
            window.removeEventListener('resize', this._onWinResize);
        }
        if (this.root && this.root.parentNode) {
            this.root.parentNode.removeChild(this.root);
        }
        if (this.menu && this.menu.parentNode) {
            this.menu.parentNode.removeChild(this.menu);
        }
    };

    window.SiteBuilderModelPicker = {
        init: function (container, options) {
            if (!container) {
                return null;
            }
            var picker = new Picker(container, options);
            return picker.init(options && options.value !== undefined ? options.value : undefined);
        }
    };
})();
