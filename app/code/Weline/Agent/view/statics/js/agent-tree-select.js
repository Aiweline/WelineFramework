/**
 * WelineTreeSelect —— 通用树形搜索选择组件
 *
 * 参照 OPS(7899) 智能体选择器 / WelineModelPicker：按钮 + 固定定位菜单、
 * 顶部关键字搜索（命中后扁平列出带路径）、树形 hover 展开 + pin 固定。
 * 与原生 <select> 解耦：attach(select, opts) 后组件接管展示，
 * 选中时回写 select.value 并派发 change 事件——既有业务代码零改动。
 *
 * 节点结构（opts.nodes / opts.topNodes）：
 *   叶子：  { value:'2', label:'SEO 助手', sub:'seo_assistant', search:'额外检索词' }
 *   分组：  { label:'总监', count:3, children:[...] }              // 不可选
 *   混合：  { value:'4', label:'总监', sub:'director', children:[…] } // 可选且有下级
 *
 * 用法：
 *   WelineTreeSelect.attach(sel, { nodes:[…], placeholder:'选择角色',
 *       searchPlaceholder:'搜索角色…', onPick: fn(value) });
 *   instance.getValue() / setValue(v) / refresh({nodes,topNodes}) / destroy() / _syncFromSelect()
 */
(function () {
    'use strict';

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function leafCount(node) {
        if (!node.children || !node.children.length) return node.value != null ? 1 : 0;
        return node.children.reduce(function (n, c) { return n + leafCount(c); }, 0);
    }

    function nodeHay(node) {
        return (node.label || '') + ' ' + (node.sub || '') + ' ' + (node.search || '');
    }

    /* ================= 树渲染 ================= */

    /* 过滤：节点自身命中 → 保留整棵子树；否则递归过滤 children，
       有命中后代则保留（children 已过滤）。返回 null 表示整枝无命中。 */
    function filterNode(node, q) {
        var selfHit = nodeHay(node).toLowerCase().indexOf(q) >= 0;
        if (selfHit) {
            return { label: node.label, sub: node.sub, value: node.value,
                     count: node.count != null ? node.count : leafCount(node),
                     search: node.search, children: node.children };
        }
        if (node.children && node.children.length) {
            var kids = [];
            node.children.forEach(function (c) {
                var f = filterNode(c, q);
                if (f) kids.push(f);
            });
            if (kids.length) {
                return { label: node.label, sub: node.sub, value: node.value,
                         count: kids.length, search: node.search, children: kids };
            }
        }
        return null;
    }

    /* 搜索结果：扁平列出所有「自身命中」的可选节点，sub 显示祖先路径。
       组标签命中时，其全部可选后代一并列出（路径含该组）。 */
    function searchFlat(nodes, q, basePath, out) {
        out = out || [];
        nodes.forEach(function (n) {
            var path = basePath.concat(n.label || '');
            var selfHit = nodeHay(n).toLowerCase().indexOf(q) >= 0;
            if (n.value != null && selfHit) {
                out.push({ node: n, path: basePath });
            } else if (n.value == null && selfHit && n.children) {
                collectSelectable(n.children, path, out);
            }
            if (n.children && n.children.length) {
                searchFlat(n.children, q, path, out);
            }
        });
        return out;
    }

    function collectSelectable(nodes, path, out) {
        nodes.forEach(function (n) {
            var p2 = path.concat(n.label || '');
            if (n.value != null) out.push({ node: n, path: path });
            if (n.children && n.children.length) collectSelectable(n.children, p2, out);
        });
    }

    /* ================= 组件 ================= */
    var styleInjected = false;
    function injectStyle() {
        if (styleInjected) return;
        styleInjected = true;
        var css = ''
            // 主题桥接：--w-* 私有命名空间映射到页面 --ac-*(chat)/--af-*(flow) 令牌
            + '.wts-root,.wts-menu{'
            + '--w-surface:var(--ac-bg-panel,#fff);'
            + '--w-input:var(--ac-bg-input,#fff);'
            + '--w-border:var(--ac-border,#d0d5dd);'
            + '--w-text:var(--ac-text,#1f2937);'
            + '--w-text-2:var(--ac-text-2,#667085);'
            + '--w-text-3:var(--ac-text-3,#98a2b3);'
            + '--w-accent:var(--ac-accent,#4f46e5);'
            + '--w-accent-soft:var(--ac-accent-soft,rgba(79,70,229,.1));'
            + '--w-hover:var(--ac-bg-hover,#f2f4f7);'
            + '--w-bg:var(--ac-bg-input,#f9fafb);}'
            + '.wts-root{position:relative;display:block;width:fit-content;max-width:100%;}'
            + '.wts-btn{width:100%;display:flex;align-items:center;gap:8px;box-sizing:border-box;'
            + 'border:1px solid var(--w-border);border-radius:8px;background:var(--w-input,var(--w-surface));'
            + 'color:var(--w-text);font-size:13px;padding:7px 10px;cursor:pointer;text-align:left;}'
            + '.wts-btn:hover{border-color:var(--w-accent);}'
            + '.wts-btn .wts-label{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}'
            + '.wts-btn .wts-caret{color:var(--w-text-3);font-size:11px;flex-shrink:0;}'
            + '.wts-menu{position:fixed;top:0;left:0;z-index:9999;'
            + 'min-width:220px;max-width:min(420px,calc(100vw - 16px));background:var(--w-surface);'
            + 'border:1px solid var(--w-border);border-radius:10px;'
            + 'box-shadow:0 16px 40px rgba(0,0,0,.18);display:flex;flex-direction:column;overflow:hidden;}'
            + '.wts-menu[hidden]{display:none;}'
            + '.wts-search{padding:8px;border-bottom:1px solid var(--w-border);flex-shrink:0;}'
            + '.wts-search input{width:100%;border:1px solid var(--w-border);border-radius:7px;'
            + 'background:var(--w-bg);padding:7px 10px;font-size:13px;color:inherit;outline:none;box-sizing:border-box;}'
            + '.wts-search input:focus{border-color:var(--w-accent);}'
            + '.wts-tree{max-height:340px;overflow-y:auto;padding:6px;}'
            + '.wts-node>.wts-children{display:none;margin:2px 0 4px 15px;padding-left:9px;'
            + 'border-left:1px solid var(--w-border);}'
            + '.wts-node:hover>.wts-children,.wts-node.pin>.wts-children,.wts-node.anc>.wts-children{display:block;}'
            + '.wts-item{display:flex;align-items:center;gap:8px;padding:6px 10px;border-radius:7px;'
            + 'font-size:13px;color:var(--w-text-2);cursor:pointer;user-select:none;white-space:nowrap;}'
            + '.wts-item:hover{background:var(--w-hover);color:var(--w-text);}'
            + '.wts-item.has-kids{color:var(--w-text);font-weight:600;}'
            + '.wts-item .wts-tick{width:14px;flex-shrink:0;color:var(--w-accent);font-size:11px;}'
            + '.wts-item.leaf.sel,.wts-item.has-kids.sel{color:var(--w-accent);}'
            + '.wts-item .wts-name{overflow:hidden;text-overflow:ellipsis;min-width:0;}'
            + '.wts-item .wts-cnt{margin-left:auto;font-size:11px;color:var(--w-text-3);font-weight:400;flex-shrink:0;}'
            + '.wts-item .wts-tw{margin-left:6px;color:var(--w-text-3);font-size:11px;transition:transform .12s;flex-shrink:0;}'
            + '.wts-node:hover>.wts-item .wts-tw,.wts-node.pin>.wts-item .wts-tw,.wts-node.anc>.wts-item .wts-tw{transform:rotate(90deg);}'
            + '.wts-item.wts-nopick{cursor:default;}'
            + '.wts-item .wts-sub{font-size:11px;color:var(--w-text-3);font-weight:400;'
            + 'overflow:hidden;text-overflow:ellipsis;max-width:160px;flex-shrink:1;}'
            + '.wts-empty{padding:20px;text-align:center;font-size:12.5px;color:var(--w-text-3);}';
        var st = document.createElement('style');
        st.setAttribute('data-wts', '1');
        st.textContent = css;
        document.head.appendChild(st);
    }

    function Picker(select, opts) {
        opts = opts || {};
        this.select = select;
        this.nodes = Array.isArray(opts.nodes) ? opts.nodes.slice() : [];
        this.topNodes = Array.isArray(opts.topNodes) ? opts.topNodes.slice() : [];
        this.placeholder = opts.placeholder || '请选择';
        this.searchPlaceholder = opts.searchPlaceholder || '搜索…';
        this.onPick = typeof opts.onPick === 'function' ? opts.onPick : null;
        this._value = '';
        this._leafMap = new Map(); // value -> {label,sub,path[]}
        this._index();
        this._build();
        this._syncFromSelect();
    }

    /* 预建 value→叶子 索引（按钮文案/选中态/搜索路径共用） */
    Picker.prototype._index = function () {
        var map = new Map();
        var walk = function (nodes, path) {
            nodes.forEach(function (n) {
                var p2 = path.concat(n.label || '');
                if (n.value != null) map.set(String(n.value), { label: n.label, sub: n.sub, path: path });
                if (n.children && n.children.length) walk(n.children, p2);
            });
        };
        walk(this.topNodes, []);
        walk(this.nodes, []);
        this._leafMap = map;
    };

    Picker.prototype._build = function () {
        injectStyle();
        var sel = this.select;
        this.root = document.createElement('div');
        this.root.className = 'wts-root';
        this.btn = document.createElement('button');
        this.btn.type = 'button';
        this.btn.className = 'wts-btn';
        this.btn.innerHTML = '<span class="wts-label"></span><span class="wts-caret">▾</span>';
        this.menu = document.createElement('div');
        this.menu.className = 'wts-menu';
        this.menu.hidden = true;
        this.search = document.createElement('div');
        this.search.className = 'wts-search';
        this.search.innerHTML = '<input type="text" placeholder="' + esc(this.searchPlaceholder) + '" autocomplete="off">';
        this.tree = document.createElement('div');
        this.tree.className = 'wts-tree';
        this.menu.appendChild(this.search);
        this.menu.appendChild(this.tree);
        this.root.appendChild(this.btn);
        // 菜单挂 body + fixed：逃逸祖先 overflow/transform 裁剪
        (document.body || document.documentElement).appendChild(this.menu);
        sel.parentNode.insertBefore(this.root, sel);
        sel.classList.add('wts-src-hidden');
        sel.style.position = 'absolute';
        sel.style.width = '1px';
        sel.style.height = '1px';
        sel.style.opacity = '0';
        sel.style.pointerEvents = 'none';
        sel.style.overflow = 'hidden';
        sel.tabIndex = -1;

        var self = this;
        this._onBtn = function (e) {
            e.stopPropagation();
            self.menu.hidden = !self.menu.hidden;
            if (!self.menu.hidden) {
                self.search.querySelector('input').value = '';
                self.renderTree();
                self._place();
                var selEl = self.tree.querySelector('.wts-item.sel');
                if (selEl && selEl.scrollIntoView) selEl.scrollIntoView({ block: 'nearest' });
                self.search.querySelector('input').focus();
            }
        };
        this._onDoc = function (e) {
            if (self.menu.hidden) return;
            if (self.root.contains(e.target) || self.menu.contains(e.target)) return;
            self.menu.hidden = true;
        };
        this._onSelChange = function () { self._syncFromSelect(); };
        this.btn.addEventListener('click', this._onBtn);
        document.addEventListener('click', this._onDoc);
        sel.addEventListener('change', this._onSelChange);
        this.search.querySelector('input').addEventListener('input', function () { self.renderTree(); });
        this.tree.addEventListener('click', function (e) {
            // chevron / 不可选分组：切换 pin 展开，不触发选中
            var tw = e.target.closest('.wts-tw');
            var nopick = e.target.closest('.wts-item.wts-nopick');
            if (tw || nopick) {
                var node = (tw || nopick).closest('.wts-node');
                if (node) node.classList.toggle('pin');
                return;
            }
            var leaf = e.target.closest('.wts-item[data-value]');
            if (!leaf) return;
            self._pick(leaf.getAttribute('data-value'));
        });
    };

    /* 子树是否含指定 value（用于把选中项祖先链标记为 anc 常驻展开） */
    Picker.prototype._subtreeHasValue = function (node, v) {
        if (v === '' || v == null) return false;
        if (node.value != null && String(node.value) === v) return true;
        var kids = node.children || [];
        for (var i = 0; i < kids.length; i++) {
            if (this._subtreeHasValue(kids[i], v)) return true;
        }
        return false;
    };

    Picker.prototype._nodeHtml = function (node, depth) {
        var self = this;
        var cur = String(this.select.value == null ? '' : this.select.value);
        var sel = String(node.value) === cur;
        var anc = !!(node.children && node.children.length && this._subtreeHasValue(node, cur));
        var tick = '<span class="wts-tick">' + (sel ? '✓' : '') + '</span>';
        var sub = node.sub ? '<span class="wts-sub">' + esc(node.sub) + '</span>' : '';
        if (node.children && node.children.length) {
            var hasKids = true;
            var kidsHtml = node.children.map(function (c) { return self._nodeHtml(c, depth + 1); }).join('');
            var cnt = leafCount(node);
            var pickable = node.value != null;
            return '<div class="wts-node' + (sel ? ' pin' : '') + (anc ? ' anc' : '') + '">'
                + '<div class="wts-item has-kids' + (sel ? ' sel' : '') + (pickable ? '' : ' wts-nopick') + '"'
                + (pickable ? ' data-value="' + esc(node.value) + '"' : '') + ' title="' + esc(node.label) + '">'
                + tick
                + '<span class="wts-name">' + esc(node.label) + '</span>'
                + (node.sub ? '<span class="wts-sub">' + esc(node.sub) + '</span>' : '')
                + '<span class="wts-cnt">' + cnt + '</span>'
                + '<span class="wts-tw">›</span></div>'
                + '<div class="wts-children">' + kidsHtml + '</div></div>';
        }
        return '<div class="wts-item leaf' + (sel ? ' sel' : '') + '" data-value="' + esc(node.value) + '" title="'
            + esc(node.label + (node.sub ? ' · ' + node.sub : '')) + '">'
            + tick + '<span class="wts-name">' + esc(node.label) + '</span>' + sub + '</div>';
    };

    Picker.prototype.renderTree = function () {
        var q = (this.search.querySelector('input').value || '').trim().toLowerCase();
        var html = '';
        if (q) {
            var hits = searchFlat(this.topNodes.concat(this.nodes), q, [], []);
            if (!hits.length) {
                html = '<div class="wts-empty">没有匹配「' + esc(q) + '」的条目</div>';
            } else {
                var cur = String(this.select.value);
                html = hits.map(function (h) {
                    var n = h.node;
                    var path = h.path.filter(Boolean).join(' / ');
                    var sub = path || n.sub || '';
                    var sel = cur === String(n.value);
                    return '<div class="wts-item leaf' + (sel ? ' sel' : '') + '" data-value="' + esc(n.value) + '"'
                        + ' title="' + esc(n.label + (sub ? ' · ' + sub : '')) + '">'
                        + '<span class="wts-tick">' + (sel ? '✓' : '') + '</span>'
                        + '<span class="wts-name">' + esc(n.label) + '</span>'
                        + (sub ? '<span class="wts-sub">' + esc(sub) + '</span>' : '') + '</div>';
                }).join('');
            }
        } else {
            var all = this.topNodes.concat(this.nodes);
            html = all.length
                ? all.map(this._nodeHtml.bind(this)).join('')
                : '<div class="wts-empty">暂无可选项</div>';
        }
        this.tree.innerHTML = html;
    };

    Picker.prototype._pick = function (value) {
        var v = String(value);
        // 兜底：select 无对应 option 时补一个，保证 value 回写生效
        if (!this.select.querySelector('option[value="' + v.replace(/"/g, '\\"') + '"]')) {
            var leaf = this._leafMap.get(v);
            var opt = document.createElement('option');
            opt.value = v;
            opt.textContent = leaf ? leaf.label : v;
            this.select.appendChild(opt);
        }
        this.select.value = v;
        this.menu.hidden = true;
        this.select.dispatchEvent(new Event('change', { bubbles: true }));
        if (this.onPick) this.onPick(v);
    };

    Picker.prototype._place = function () {
        var btn = this.btn.getBoundingClientRect();
        var menu = this.menu;
        var mh = Math.min(menu.scrollHeight || 360, 380);
        var vw = window.innerWidth, vh = window.innerHeight;
        var w = Math.min(Math.max(btn.width, 220), vw - 16);
        var left = Math.min(Math.max(8, btn.left), vw - w - 8);
        var top = btn.bottom + 6;
        if (top + mh > vh - 8) {
            top = Math.max(8, btn.top - mh - 6);
        }
        menu.style.left = left + 'px';
        menu.style.top = top + 'px';
        menu.style.minWidth = w + 'px';
        menu.style.maxHeight = Math.min(380, vh - 16) + 'px';
    };

    Picker.prototype._syncFromSelect = function () {
        var v = String(this.select.value == null ? '' : this.select.value);
        this._value = v;
        var leaf = this._leafMap.get(v);
        var label = leaf ? leaf.label : '';
        if (!label) {
            var opt = this.select.querySelector('option[value="' + v.replace(/"/g, '\\"') + '"]');
            label = opt ? opt.textContent : this.placeholder;
        }
        this.btn.querySelector('.wts-label').textContent = label || this.placeholder;
        this.btn.classList.toggle('wts-empty', !label);
    };

    Picker.prototype.getValue = function () { return this.select.value; };
    Picker.prototype.setValue = function (v) {
        this.select.value = v;
        this._syncFromSelect();
    };
    Picker.prototype.refresh = function (opts) {
        opts = opts || {};
        if (opts.nodes) this.nodes = opts.nodes.slice();
        if (opts.topNodes) this.topNodes = opts.topNodes.slice();
        this._index();
        this._syncFromSelect();
        if (!this.menu.hidden) this.renderTree();
    };
    Picker.prototype.destroy = function () {
        if (this.btn && this._onBtn) this.btn.removeEventListener('click', this._onBtn);
        if (this._onDoc) document.removeEventListener('click', this._onDoc);
        if (this.select && this._onSelChange) this.select.removeEventListener('change', this._onSelChange);
        if (this.root && this.root.parentNode) this.root.parentNode.removeChild(this.root);
        if (this.menu && this.menu.parentNode) this.menu.parentNode.removeChild(this.menu);
        if (this.select) {
            this.select.classList.remove('wts-src-hidden');
            this.select.style.position = '';
            this.select.style.width = '';
            this.select.style.height = '';
            this.select.style.opacity = '';
            this.select.style.pointerEvents = '';
            this.select.style.overflow = '';
            this.select.tabIndex = 0;
        }
    };

    window.WelineTreeSelect = {
        attach: function (select, opts) { return new Picker(select, opts); },
    };
})();
