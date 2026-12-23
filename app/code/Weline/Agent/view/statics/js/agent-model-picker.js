/**
 * WelineModelPicker —— 通用模型选择组件（树形搜索选择）
 *
 * 参照 OPS(7899) 模型菜单：模型族 / 供应商 双视图、关键字搜索、层级内搜索、
 * hover 展开 + pin 固定。与原生 <select> 解耦：attach(select, opts) 后组件
 * 接管展示，选中时回写 select.value 并派发 change 事件——既有业务代码零改动。
 *
 * 用法：
 *   WelineModelPicker.attach(document.getElementById('modelSel'), {
 *       models: [{code,name,supplier,ctx_label,is_default,id?}],
 *       placeholder: '选择模型',
 *       emptyOption: {value:'', label:'— 角色默认模型 —'},   // 可选，置顶伪选项
 *       extraOptions: [{value:'__auto__', label:'自动'}],     // 可选，置顶伪选项
 *       onReady: fn(instance)
 *   });
 *   instance.getValue() / instance.setValue(code) / instance.destroy()
 */
(function () {
    'use strict';

    /* ================= 族/供应商归类（移植自 OPS app.html） ================= */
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
        kling: '视频生成', hailuo: '视频生成', wan: '视频生成', vidu: '视频生成',
    };
    var FAMILY_RANK = [
        'gpt', 'chatgpt', 'o1', 'o3', 'o4', 'claude', 'gemini', 'deepseek',
        'qwen', 'qwq', 'llama', 'mistral', 'mixtral', 'codestral', 'grok',
        'command', 'phi', 'glm', 'chatglm', 'kimi', 'minimax', 'abab',
        'doubao', 'ernie', 'hunyuan', 'step', 'yi', 'solar', 'nova', 'jamba',
        'whisper', 'embed', 'embedding', 'rerank',
        'dall', 'flux', 'seedream', 'imagen', 'stable', 'sdxl',
        'seedance', 'sora', 'runway', 'pika', 'kling', 'hailuo', 'wan', 'vidu',
    ];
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
        groq: 'Groq', cerebras: 'Cerebras',
        magpie: 'Magpie', workbuddy: 'WorkBuddy', ollama: 'Ollama',
        lmstudio: 'LM Studio', vllm: 'vLLM', pollinations: 'Pollinations', ai_work: 'AI.Work',
    };
    var GENERIC_SEG = { accounts: 1, model: 1, models: 1, api: 1, v1: 1, hf: 1, huggingface: 1, endpoint: 1, endpoints: 1 };
    var FAMILY_VENDOR = {
        'OpenAI GPT': 'OpenAI', 'OpenAI o 系列': 'OpenAI', 'Claude': 'Anthropic',
        'Gemini': 'Google', 'DeepSeek': 'DeepSeek', 'Qwen': '阿里', 'QwQ': '阿里',
        'Llama': 'Meta', 'Mistral': 'Mistral', 'Grok': 'xAI', 'Command': 'Cohere',
        'Phi': 'Microsoft', 'GLM': '智谱', 'Kimi': '月之暗面', 'MiniMax': 'MiniMax',
        '豆包': '字节', '文心 ERNIE': '百度', '混元': '腾讯', '阶跃星辰': '阶跃星辰',
        'Yi': '零一万物', 'Solar': 'Upstage', 'Nova': 'Amazon', 'Jamba': 'AI21',
        'Whisper': 'OpenAI', '图像生成': '图像/视频', '视频生成': '图像/视频',
        'Embedding': 'Embedding', 'Rerank': 'Embedding', '其他': '其他',
    };
    var LEVEL_SEARCH_MIN = 10;
    var VIEW_KEY = 'wmp.modelView';

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function modelName(m) { return (m && (m.name || m.code)) || ''; }
    function modelHay(m) {
        return ((m.code || '') + ' ' + modelName(m) + ' ' + (m.supplier || '')).toLowerCase();
    }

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
        if (!tok) return '';
        var low = String(name || '').toLowerCase();
        var i = low.indexOf(tok);
        var rest = i >= 0 ? low.slice(i + tok.length) : '';
        rest = rest.replace(/^[^a-z0-9]+/, '');
        rest = rest.replace(/[-_.]?\d{8}.*$/, '');
        rest = rest.replace(/[-_.]?\d{4}[-_.]\d{2}[-_.]\d{2}.*$/, '');
        rest = rest.replace(/^[-_.]+|[-_.]+$/g, '');
        return rest;
    }

    /* auto-free 免费模型供应商组：code/name 含 free 关键字的模型统一归入
       「auto-free」供应商节点（仅供应商视图；模型族视图不受影响）。
       供应商视图按数量降序，auto-free 通常为最大分组自然置顶。 */
    var FREE_MODEL_RE = /free/i;
    function isFreeModel(m) {
        return FREE_MODEL_RE.test(((m && m.code) || '') + ' ' + modelName(m));
    }

    function modelVendor(m) {
        if (isFreeModel(m)) return 'auto-free';
        var name = (m.code || '') + '/' + modelName(m);
        var low = name.toLowerCase();
        var segs = low.split(/[/ :]+/).filter(Boolean);
        if (segs.length > 1) {
            for (var i = 0; i < segs.length - 1; i++) {
                var s = segs[i];
                if (GENERIC_SEG[s]) continue;
                if (VENDOR_ALIAS[s]) return VENDOR_ALIAS[s];
                return s.split(/[-_]+/).map(function (w) {
                    return w ? w[0].toUpperCase() + w.slice(1) : w;
                }).join(' ');
            }
        }
        var toks = low.split(/[^a-z0-9]+/).filter(Boolean);
        for (var j = 0; j < toks.length; j++) {
            if (VENDOR_ALIAS[toks[j]]) return VENDOR_ALIAS[toks[j]];
        }
        var sup = String(m.supplier || '').trim();
        if (sup !== '') return sup;
        return FAMILY_VENDOR[modelFamily(modelName(m)).label] || '其他';
    }

    function familyNodes(models) {
        var fams = new Map();
        models.forEach(function (m) {
            var f = modelFamily(modelName(m) + ' ' + (m.code || ''));
            if (!fams.has(f.label)) {
                fams.set(f.label, { label: f.label, rank: f.rank, vars: new Map(), total: 0 });
            }
            var fam = fams.get(f.label);
            fam.total++;
            var v = modelVariant(modelName(m), f.tok) || modelVariant(m.code, f.tok) || '默认';
            if (!fam.vars.has(v)) fam.vars.set(v, []);
            fam.vars.get(v).push(m);
        });
        var out = [];
        fams.forEach(function (fam) {
            var variants = Array.from(fam.vars.entries()).sort(function (a, b) { return a[0].localeCompare(b[0]); });
            var children;
            if (fam.total <= 6 || fam.vars.size <= 1) {
                var flat = [];
                fam.vars.forEach(function (arr) { flat = flat.concat(arr); });
                children = flat.sort(function (a, b) { return modelName(a).localeCompare(modelName(b)); })
                    .map(function (m) { return { model: m }; });
            } else {
                children = variants.map(function (pair) {
                    return {
                        label: pair[0], count: pair[1].length,
                        children: pair[1].sort(function (a, b) { return modelName(a).localeCompare(modelName(b)); })
                            .map(function (m) { return { model: m }; }),
                    };
                });
            }
            out.push({ label: fam.label, count: fam.total, rank: fam.rank, children: children });
        });
        return out.sort(function (a, b) { return a.rank - b.rank || a.label.localeCompare(b.label); });
    }

    function vendorNodes(models) {
        var map = new Map();
        models.forEach(function (m) {
            var v = modelVendor(m);
            if (!map.has(v)) map.set(v, []);
            map.get(v).push(m);
        });
        var out = [];
        map.forEach(function (arr, label) {
            var fams = familyNodes(arr);
            var children = fams.length === 1 ? fams[0].children : fams;
            // auto-free 分组首项 = 自动路由（按 free 名字/code 识别），不再要求手动挑具体模型。
            // 同名归并可能把 auto/free 路由行并进 alternatives（显示名与直连行相同），
            // 从 alternatives 里找回它，保证「自动」项始终可选。
            if (label === 'auto-free') {
                var router = arr.filter(function (m) { return String(m.code || '') === 'auto/free'; })[0];
                if (!router) {
                    for (var ri = 0; ri < arr.length; ri++) {
                        var alts = arr[ri].alternatives || [];
                        if (alts.indexOf('auto/free') >= 0) {
                            router = { code: 'auto/free', name: 'Free Models Router', supplier: arr[ri].supplier };
                            break;
                        }
                    }
                }
                if (!router) router = arr.filter(isFreeModel)[0];
                if (router) {
                    router = Object.assign({}, router, { ctx_auto: true, code: router.code || 'auto/free' });
                    children = [{ model: router, label: '⚡ 自动（按 free 名/code 路由）' }].concat(children);
                }
            }
            out.push({
                label: label, count: arr.length,
                children: children,
            });
        });
        return out.sort(function (a, b) { return b.count - a.count || a.label.localeCompare(b.label); });
    }

    /* ================= 树渲染 ================= */
    function filterNode(node, q) {
        if (node.model) {
            return modelHay(node.model).indexOf(q) >= 0 ? node : null;
        }
        if (node.label.toLowerCase().indexOf(q) >= 0) {
            return { label: node.label, count: node.count, children: node.children };
        }
        var kids = [];
        node.children.forEach(function (c) {
            var f = filterNode(c, q);
            if (f) kids.push(f);
        });
        return kids.length ? { label: node.label, count: kids.length, children: kids } : null;
    }

    /* ================= 组件 ================= */
    var styleInjected = false;
    function injectStyle() {
        if (styleInjected) return;
        styleInjected = true;
        var css = ''
            // 主题桥接：页面统一用 --af-*(flow)/--ac-*(chat) 深色令牌，--w-* 是组件私有命名空间。
            // 在组件根/菜单上把 --w-* 映射到页面令牌（:root 定义，body 上的菜单也能继承到），
            // 两套页面令牌都缺失时回落组件自带浅色默认值。
            + '.wmp-root,.wmp-menu{'
            + '--w-surface:var(--af-bg-panel,var(--ac-bg-panel,#fff));'
            + '--w-input:var(--af-bg-input,var(--ac-bg-input,#fff));'
            + '--w-border:var(--af-border,var(--ac-border,#d0d5dd));'
            + '--w-text:var(--af-text,var(--ac-text,#1f2937));'
            + '--w-text-2:var(--af-text-2,var(--ac-text-2,#667085));'
            + '--w-text-3:var(--af-text-3,var(--ac-text-3,#98a2b3));'
            + '--w-accent:var(--af-accent,var(--ac-accent,#4f46e5));'
            + '--w-accent-soft:var(--af-accent-soft,var(--ac-accent-soft,rgba(79,70,229,.1)));'
            + '--w-hover:var(--af-bg-hover,var(--ac-bg-hover,#f2f4f7));'
            + '--w-bg:var(--af-bg-input,var(--ac-bg-input,#f9fafb));}'
            // 宽度收缩到内容：不再撑满容器，最长模型名由 max-width:100% + 省略号兜底
            + '.wmp-root{position:relative;display:block;width:fit-content;max-width:100%;}'
            + '.wmp-btn{width:100%;display:flex;align-items:center;gap:8px;box-sizing:border-box;'
            + 'border:1px solid var(--w-border,#d0d5dd);border-radius:8px;background:var(--w-input,var(--w-surface,#fff));'
            + 'color:var(--w-text,#1f2937);font-size:13px;padding:7px 10px;cursor:pointer;text-align:left;}'
            + '.wmp-btn:hover{border-color:var(--w-accent,#4f46e5);}'
            + '.wmp-btn .wmp-label{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}'
            + '.wmp-btn .wmp-caret{color:var(--w-text-3,#98a2b3);font-size:11px;flex-shrink:0;}'
            + '.wmp-menu{position:fixed;top:0;left:0;z-index:9999;'
            + 'max-width:min(520px,calc(100vw - 16px));background:var(--w-surface,#fff);'
            + 'border:1px solid var(--w-border,#d0d5dd,#e5e7eb);border-radius:10px;'
            + 'box-shadow:0 16px 40px rgba(0,0,0,.18);display:flex;flex-direction:column;overflow:hidden;}'
            + '.wmp-menu[hidden]{display:none;}'
            + '.wmp-search{padding:8px;border-bottom:1px solid var(--w-border,#e5e7eb);flex-shrink:0;}'
            + '.wmp-search input{width:100%;border:1px solid var(--w-border,#d0d5dd,#e5e7eb);border-radius:7px;'
            + 'background:var(--w-bg,#f9fafb);padding:7px 10px;font-size:13px;color:inherit;outline:none;box-sizing:border-box;}'
            + '.wmp-search input:focus{border-color:var(--w-accent,#4f46e5);}'
            + '.wmp-tabs{display:flex;gap:4px;padding:6px 8px 0;flex-shrink:0;}'
            + '.wmp-tab{border:none;background:none;font-size:12px;color:var(--w-text-2,#667085);'
            + 'padding:4px 10px;border-radius:7px;cursor:pointer;}'
            + '.wmp-tab.on{background:var(--w-accent-soft,rgba(79,70,229,.1));color:var(--w-accent,#4f46e5);font-weight:600;}'
            + '.wmp-tree{max-height:340px;overflow-y:auto;padding:6px;}'
            + '.wmp-node>.wmp-children{display:none;margin:2px 0 4px 15px;padding-left:9px;'
            + 'border-left:1px solid var(--w-border,#e5e7eb);}'
            + '.wmp-node:hover>.wmp-children,.wmp-node.pin>.wmp-children{display:block;}'
            + '.wmp-item{display:flex;align-items:center;gap:8px;padding:6px 10px;border-radius:7px;'
            + 'font-size:13px;color:var(--w-text-2,#667085);cursor:pointer;user-select:none;white-space:nowrap;}'
            + '.wmp-item:hover{background:var(--w-hover,#f2f4f7);color:var(--w-text,#1f2937);}'
            + '.wmp-item.has-kids{color:var(--w-text,#1f2937);font-weight:600;}'
            + '.wmp-item .wmp-cnt{margin-left:auto;font-size:11px;color:var(--w-text-3,#98a2b3);font-weight:400;}'
            + '.wmp-item .wmp-tw{margin-left:auto;color:var(--w-text-3,#98a2b3);font-size:11px;transition:transform .12s;}'
            + '.wmp-item.has-kids .wmp-cnt~.wmp-tw{margin-left:6px;}'
            + '.wmp-node:hover>.wmp-item .wmp-tw,.wmp-node.pin>.wmp-item .wmp-tw{transform:rotate(90deg);}'
            + '.wmp-item .wmp-tick{width:14px;flex-shrink:0;color:var(--w-accent,#4f46e5);font-size:11px;}'
            + '.wmp-item.leaf.sel{color:var(--w-accent,#4f46e5);font-weight:600;}'
            + '.wmp-item.leaf .wmp-name{overflow:hidden;text-overflow:ellipsis;}'
            + '.wmp-item .wmp-sub{font-size:11px;color:var(--w-text-3,#98a2b3);font-weight:400;'
            + 'overflow:hidden;text-overflow:ellipsis;max-width:180px;flex-shrink:1;}'
            + '.wmp-extra{border-bottom:1px solid var(--w-border,#e5e7eb);padding:4px;flex-shrink:0;}'
            + '.wmp-empty{padding:20px;text-align:center;font-size:12.5px;color:var(--w-text-3,#98a2b3);}'
            + '.wmp-lvl-search{width:calc(100% - 12px);margin:4px 6px;border:1px solid var(--w-border,#e5e7eb);'
            + 'border-radius:6px;padding:4px 8px;font-size:12px;outline:none;box-sizing:border-box;}'
            + '.wmp-lvl-search:focus{border-color:var(--w-accent,#4f46e5);}';
        var st = document.createElement('style');
        st.setAttribute('data-wmp', '1');
        st.textContent = css;
        document.head.appendChild(st);
    }

    function Picker(select, opts) {
        opts = opts || {};
        this.select = select;
        this.models = Array.isArray(opts.models) ? opts.models.slice() : [];
        this.placeholder = opts.placeholder || '选择模型';
        this.emptyOption = opts.emptyOption || null;
        this.extraOptions = Array.isArray(opts.extraOptions) ? opts.extraOptions.slice() : [];
        // valueField：select 值取模型的哪个字段（默认 code，缺省回退 id）；
        // 后端表单按模型 id 提交时传 'id'
        this.valueField = opts.valueField || '';
        this.onChange = typeof opts.onChange === 'function' ? opts.onChange : null;
        this.onReady = typeof opts.onReady === 'function' ? opts.onReady : null;
        this.view = 'family';
        try { this.view = localStorage.getItem(VIEW_KEY) || 'family'; } catch (e) { }
        if (this.view !== 'vendor') this.view = 'family';
        this._nid = 0;
        this._nodeMap = new Map();
        this._build();
        this._syncFromSelect();
        if (this.onReady) this.onReady(this);
    }

    Picker.prototype._build = function () {
        injectStyle();
        var sel = this.select;
        this.root = document.createElement('div');
        this.root.className = 'wmp-root';
        this.btn = document.createElement('button');
        this.btn.type = 'button';
        this.btn.className = 'wmp-btn';
        this.btn.innerHTML = '<span class="wmp-label"></span><span class="wmp-caret">▾</span>';
        this.menu = document.createElement('div');
        this.menu.className = 'wmp-menu';
        this.menu.hidden = true;
        this.search = document.createElement('div');
        this.search.className = 'wmp-search';
        this.search.innerHTML = '<input type="text" placeholder="搜索模型…" autocomplete="off">';
        var tabs = document.createElement('div');
        tabs.className = 'wmp-tabs';
        tabs.innerHTML = '<button type="button" class="wmp-tab" data-view="family">模型族</button>'
            + '<button type="button" class="wmp-tab" data-view="vendor">供应商</button>';
        this.tree = document.createElement('div');
        this.tree.className = 'wmp-tree';
        this.menu.appendChild(this.search);
        this.menu.appendChild(tabs);
        this.menu.appendChild(this.tree);
        this.root.appendChild(this.btn);
        // 菜单挂到 body + position:fixed：逃逸 .af-stage/.af-chat 等祖先 overflow/transform 裁剪，
        // 打开时由 _place() 按视口边界定坐标（下方空间不足自动上翻并限高）
        (document.body || document.documentElement).appendChild(this.menu);
        sel.parentNode.insertBefore(this.root, sel);
        sel.classList.add('wmp-src-hidden');
        sel.style.position = 'absolute';
        sel.style.width = '1px';
        sel.style.height = '1px';
        sel.style.opacity = '0';
        sel.style.pointerEvents = 'none';
        sel.style.overflow = 'hidden';
        sel.tabIndex = -1;

        var self = this;
        this.btn.addEventListener('click', function (e) {
            e.stopPropagation();
            self.menu.hidden = !self.menu.hidden;
            if (!self.menu.hidden) {
                self.search.querySelector('input').value = '';
                self.renderTree();
                self._place();
                self.search.querySelector('input').focus();
            }
        });
        // 外部代码直接改 select.value 并派发 change 时同步按钮文案
        sel.addEventListener('change', function () { self._syncFromSelect(); });
        this.search.querySelector('input').addEventListener('input', function () { self.renderTree(); });
        tabs.addEventListener('click', function (e) {
            var b = e.target.closest('.wmp-tab');
            if (!b || self.view === b.dataset.view) return;
            self.view = b.dataset.view;
            try { localStorage.setItem(VIEW_KEY, self.view); } catch (err) { }
            self.renderTree();
        });
        this.tree.addEventListener('input', function (e) {
            var inp = e.target.closest('.wmp-lvl-search');
            if (!inp) return;
            var node = self._nodeMap.get(+inp.dataset.nid);
            var res = inp.parentElement.querySelector(':scope > .wmp-lvl-results');
            if (!node || !res) return;
            var q = inp.value.trim().toLowerCase();
            if (!q) { res.innerHTML = node.children.map(self._nodeHtml.bind(self)).join(''); return; }
            var hits = node.children.map(function (c) { return filterNode(c, q); }).filter(Boolean);
            res.innerHTML = hits.length ? hits.map(self._nodeHtml.bind(self)).join('') : '<div class="wmp-empty">此级内无匹配</div>';
        });
        this.tree.addEventListener('click', function (e) {
            var leaf = e.target.closest('.wmp-item.leaf');
            if (leaf) { self._pick(leaf.dataset.value); return; }
            var item = e.target.closest('.wmp-item.has-kids');
            if (item) item.parentElement.classList.toggle('pin');
        });
        // 文档级监听全局共享（避免节点卡片反复渲染造成监听泄漏）：
        // 任一 picker 菜单打开时统一处理 click/Esc
        registerGlobal(this);
    };

    /* ---- 全局菜单管理：同一时间只允许一个菜单展开 ---- */
    var livePickers = [];
    var globalBound = false;
    function registerGlobal(p) {
        if (livePickers.indexOf(p) < 0) livePickers.push(p);
        if (globalBound) return;
        globalBound = true;
        document.addEventListener('click', function (e) {
            livePickers.slice().forEach(function (p) {
                if (!p.menu || p.menu.hidden) return;
                // 菜单已挂到 body：点菜单内部不算外部点击
                if (!p.root.contains(e.target) && !p.menu.contains(e.target)) p.menu.hidden = true;
            });
        });
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            livePickers.slice().forEach(function (p) {
                if (p.menu && !p.menu.hidden) p.menu.hidden = true;
            });
        });
        // fixed 菜单不随滚动/缩放移动：任一滚动容器（capture 覆盖 .af-stage 等）或窗口变化时收起
        var closeAll = function () {
            livePickers.slice().forEach(function (p) {
                if (p.menu && !p.menu.hidden) p.menu.hidden = true;
            });
        };
        window.addEventListener('scroll', closeAll, true);
        window.addEventListener('resize', closeAll);
    }
    function unregisterGlobal(p) {
        var i = livePickers.indexOf(p);
        if (i >= 0) livePickers.splice(i, 1);
    }

    Picker.prototype._ensureOption = function (value) {
        var sel = this.select;
        for (var i = 0; i < sel.options.length; i++) {
            if (sel.options[i].value === value) return sel.options[i];
        }
        var opt = document.createElement('option');
        opt.value = value;
        opt.textContent = value === '' ? (this.emptyOption ? this.emptyOption.label : '') : value;
        sel.appendChild(opt);
        return opt;
    };

    /* 模型的 select 值：valueField 指定字段优先，否则 code → id */
    Picker.prototype._mval = function (m) {
        if (!m) return '';
        if (this.valueField && m[this.valueField] != null && m[this.valueField] !== '') return m[this.valueField];
        return (m.code != null && m.code !== '') ? m.code : m.id;
    };

    Picker.prototype._pick = function (value) {
        var self = this;
        this._ensureOption(value);
        if (this.select.value !== value) {
            this.select.value = value;
            this.select.dispatchEvent(new Event('change', { bubbles: true }));
        }
        this.menu.hidden = true;
        this._syncFromSelect();
        if (this.onChange) {
            var m = null;
            for (var i = 0; i < this.models.length; i++) {
                if (String(this._mval(this.models[i])) === String(value)) { m = this.models[i]; break; }
            }
            this.onChange(value, m);
        }
    };

    /**
     * 菜单定位（position:fixed 相对视口）：默认向下展开；
     * 下方空间不足且上方更宽裕时上翻（bottom 定位），并把 max-height
     * 限制在可用空间内（.wmp-tree 自身 overflow-y:auto 兜底滚动）。
     * 水平方向优先左对齐，右溢出时尝试右对齐，再不行钳制在视口内。
     */
    Picker.prototype._place = function () {
        var menu = this.menu;
        var rect = this.root.getBoundingClientRect();
        var vw = window.innerWidth, vh = window.innerHeight;
        var GAP = 6, M = 8;
        menu.style.maxHeight = 'none';
        menu.style.width = Math.max(300, rect.width) + 'px';
        menu.style.top = '0px';
        menu.style.left = '0px';
        menu.style.bottom = 'auto';
        var need = menu.offsetHeight;
        var below = vh - rect.bottom - GAP - M;
        var above = rect.top - GAP - M;
        var openUp = below < need && above > below;
        var space = openUp ? above : below;
        menu.style.maxHeight = Math.max(140, Math.min(need, space)) + 'px';
        var w = menu.offsetWidth;
        var left = rect.left;
        if (left + w > vw - M) left = rect.right - w;
        if (left + w > vw - M) left = vw - w - M;
        if (left < M) left = M;
        menu.style.left = left + 'px';
        if (openUp) {
            menu.style.top = 'auto';
            menu.style.bottom = (vh - rect.top + GAP) + 'px';
        } else {
            menu.style.bottom = 'auto';
            menu.style.top = (rect.bottom + GAP) + 'px';
        }
    };

    Picker.prototype._syncFromSelect = function () {
        var v = this.select.value;
        var label = '';
        if (v === '' && this.emptyOption) {
            label = this.emptyOption.label;
        } else {
            var extra = null;
            for (var i = 0; i < this.extraOptions.length; i++) {
                if (this.extraOptions[i].value === v) { extra = this.extraOptions[i]; break; }
            }
            if (extra) {
                label = extra.label;
            } else {
                for (var j = 0; j < this.models.length; j++) {
                    var m = this.models[j];
                    if (String(this._mval(m)) === String(v)) {
                        label = modelName(m);
                        if (m.ctx_auto) label += ' · 自动';
                        else if (m.ctx_label) label += ' · ' + m.ctx_label;
                        break;
                    }
                }
                if (label === '') {
                    // 兜底：select 自身选中项文本（如 __auto__ 等动态伪选项）
                    var selOpt = this.select.options[this.select.selectedIndex];
                    if (selOpt) label = selOpt.textContent;
                }
                if (label === '') label = v !== '' ? v : this.placeholder;
            }
        }
        this.btn.querySelector('.wmp-label').textContent = label || this.placeholder;
        this._value = v;
    };

    Picker.prototype.setValue = function (v) {
        this._ensureOption(v);
        this.select.value = v;
        this.select.dispatchEvent(new Event('change', { bubbles: true }));
        this._syncFromSelect();
    };

    Picker.prototype.getValue = function () { return this.select.value; };

    Picker.prototype.refresh = function (models) {
        if (Array.isArray(models)) this.models = models.slice();
        this._nid = 0;
        this._nodeMap = new Map();
        this._syncFromSelect();
        if (!this.menu.hidden) this.renderTree();
    };

    Picker.prototype.destroy = function () {
        unregisterGlobal(this);
        this.root.parentNode.removeChild(this.root);
        if (this.menu && this.menu.parentNode) this.menu.parentNode.removeChild(this.menu);
        this.select.classList.remove('wmp-src-hidden');
        this.select.style.position = '';
        this.select.style.width = '';
        this.select.style.height = '';
        this.select.style.opacity = '';
        this.select.style.pointerEvents = '';
        this.select.style.overflow = '';
        this.select.tabIndex = 0;
    };

    /* ---- 树渲染 ---- */
    Picker.prototype._nodeHtml = function (node) {
        if (node.model) return this._leafHtml(node.model, node.label);
        var nid = this._ensureNid(node);
        var self = this;
        var inner = node.children.map(function (c) { return self._nodeHtml(c); }).join('');
        return '<div class="wmp-node">'
            + '<div class="wmp-item has-kids"><span class="wmp-name">' + esc(node.label) + '</span>'
            + '<span class="wmp-cnt">' + node.count + '</span><span class="wmp-tw">›</span></div>'
            + '<div class="wmp-children" data-nid="' + nid + '">'
            + (node.children.length >= LEVEL_SEARCH_MIN
                ? '<input class="wmp-lvl-search" data-nid="' + nid + '" placeholder="搜索此级 ' + node.children.length + ' 项…" autocomplete="off">' : '')
            + '<div class="wmp-lvl-results" data-nid="' + nid + '">' + inner + '</div>'
            + '</div></div>';
    };

    Picker.prototype._ensureNid = function (node) {
        if (node.nid == null) { node.nid = ++this._nid; this._nodeMap.set(node.nid, node); }
        return node.nid;
    };

    Picker.prototype._leafHtml = function (m, label) {
        var cur = this.getValue();
        var mv = this._mval(m);
        var sel = String(mv) === String(cur);
        var shown = label || modelName(m);
        var tip = shown + (m.code ? ' · ' + m.code : '') + (m.supplier ? ' · ' + m.supplier : '');
        var sub = [];
        if (m.supplier) sub.push(m.supplier);
        if (m.ctx_auto) sub.push('自动'); else if (m.ctx_label) sub.push(m.ctx_label);
        if (m.is_default) sub.push('默认');
        return '<div class="wmp-item leaf' + (sel ? ' sel' : '') + '" data-value="' + esc(mv) + '">'
            + '<span class="wmp-tick">' + (sel ? '✓' : '') + '</span>'
            + '<span class="wmp-name" title="' + esc(tip) + '">' + esc(shown) + '</span>'
            + (sub.length ? '<span class="wmp-sub">' + esc(sub.join(' · ')) + '</span>' : '')
            + '</div>';
    };

    Picker.prototype._extraLeafHtml = function (opt) {
        var cur = this.getValue();
        var sel = opt.value === cur;
        return '<div class="wmp-item leaf' + (sel ? ' sel' : '') + '" data-value="' + esc(opt.value) + '">'
            + '<span class="wmp-tick">' + (sel ? '✓' : '') + '</span>'
            + '<span class="wmp-name">' + esc(opt.label) + '</span></div>';
    };

    Picker.prototype.renderTree = function () {
        var self = this;
        this._nid = 0;
        this._nodeMap = new Map();
        var tabsHtml = '';
        Array.prototype.forEach.call(this.menu.querySelectorAll('.wmp-tab'), function (b) {
            b.classList.toggle('on', b.dataset.view === self.view);
        });
        var q = (this.search.querySelector('input').value || '').trim().toLowerCase();
        var extras = [];
        if (this.emptyOption) extras.push(this.emptyOption);
        this.extraOptions.forEach(function (o) { extras.push(o); });
        if (q) {
            var hits = this.models.filter(function (m) { return modelHay(m).indexOf(q) >= 0; });
            var exHits = extras.filter(function (o) {
                return (o.label || '').toLowerCase().indexOf(q) >= 0 || (o.value || '').toLowerCase().indexOf(q) >= 0;
            });
            var html = exHits.map(function (o) { return self._extraLeafHtml(o); }).join('');
            html += hits.length
                ? hits.map(function (m) { return self._leafHtml(m); }).join('')
                : (exHits.length ? '' : '<div class="wmp-empty">没有匹配「' + esc(q) + '」的模型</div>');
            this.tree.innerHTML = html;
            return;
        }
        var extraHtml = extras.map(function (o) { return self._extraLeafHtml(o); }).join('');
        if (!this.models.length) {
            this.tree.innerHTML = extraHtml + '<div class="wmp-empty">暂无模型</div>';
            return;
        }
        var nodes = this.view === 'vendor' ? vendorNodes(this.models) : familyNodes(this.models);
        var lvlSearch = nodes.length >= LEVEL_SEARCH_MIN
            ? '<input class="wmp-lvl-search" data-nid="0" placeholder="搜索 ' + nodes.length + ' 个分组…" autocomplete="off">' : '';
        // 顶层伪选项固定置顶（不参与树搜索），包一层独立容器避免被层级搜索重建覆盖
        this.tree.innerHTML = '<div class="wmp-extra">' + extraHtml + '</div>'
            + lvlSearch
            + '<div class="wmp-lvl-results">' + nodes.map(this._nodeHtml.bind(this)).join('') + '</div>';
    };

    /* ================= 公开 API ================= */
    window.WelineModelPicker = {
        attach: function (select, opts) {
            return new Picker(select, opts);
        },
        fetchModels: function (url) {
            url = url || '/agent/api/v1/chat/models';
            return fetch(url, { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.success && res.data && Array.isArray(res.data.models)) {
                        return res.data.models;
                    }
                    return [];
                })
                .catch(function () { return []; });
        },
    };
})();
