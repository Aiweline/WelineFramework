/**
 * weline 面板「开发者」标签：模板来源标记开关与本页模板树（Provider 异步水合 bundle）。
 */
(function (window, document) {
    'use strict';

    var TAB_ID = 'developer';

    function esc(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function isActive() {
        return !!document.querySelector('script[data-weline-template-inspector]');
    }

    function label(ctx, key, fallback) {
        return (ctx.labels && ctx.labels[key]) || fallback;
    }

    function matches(entry, keyword) {
        return [entry.path, entry.module, entry.hook].join('\n').toLowerCase().indexOf(keyword) !== -1;
    }

    function buildRow(entry, keyword, stats, ctx, state) {
        var selfMatched = keyword === '' || matches(entry, keyword);
        var children = (entry.children || []).map(function (child) {
            return buildRow(child, selfMatched ? '' : keyword, stats, ctx, state);
        }).filter(Boolean);
        if (!selfMatched && children.length === 0) {
            return null;
        }
        stats.refs += 1;
        stats.files.add(entry.path);

        var li = document.createElement('li');
        var row = document.createElement('div');
        row.className = 'wpa-dev-row';
        var locate = document.createElement('button');
        locate.type = 'button';
        locate.className = 'wpa-dev-locate';
        locate.title = label(ctx, 'locate', '在页面上定位');

        var kind = document.createElement('span');
        kind.className = 'wpa-dev-badge';
        kind.textContent = entry.kindLabel || '';
        var code = document.createElement('code');
        code.textContent = entry.path;
        var small = document.createElement('small');
        small.textContent = entry.hook || entry.module || '';
        locate.appendChild(kind);
        locate.appendChild(code);
        locate.appendChild(small);

        var inspector = window.WelineTemplateInspector;
        var visible = inspector && inspector.isVisible ? inspector.isVisible(entry) : false;
        locate.disabled = !visible;
        locate.addEventListener('click', function () {
            ctx.collapse();
            if (window.WelineTemplateInspector) {
                window.WelineTemplateInspector.locate(entry);
            }
        });

        row.appendChild(locate);
        if (!visible) {
            var hiddenTag = document.createElement('small');
            hiddenTag.textContent = label(ctx, 'hidden', '页面上不可见');
            row.appendChild(hiddenTag);
        }
        var copyBtn = document.createElement('button');
        copyBtn.type = 'button';
        copyBtn.className = 'wpa-dev-btn';
        copyBtn.textContent = label(ctx, 'copyPath', '复制路径');
        copyBtn.addEventListener('click', function () {
            ctx.copy(entry.path).then(function () {
                state.message.textContent = label(ctx, 'copied', '已复制') + ' ' + entry.path;
            });
        });
        row.appendChild(copyBtn);
        li.appendChild(row);

        if (children.length) {
            var ul = document.createElement('ul');
            children.forEach(function (child) { ul.appendChild(child); });
            li.appendChild(ul);
        }
        return li;
    }

    function mount(root, ctx) {
        root.innerHTML =
            '<div class="wpa-dev">' +
                '<div class="wpa-dev-head">' +
                    '<strong data-field="title"></strong> ' +
                    '<span class="wpa-dev-badge" data-field="state-off"></span>' +
                    '<span class="wpa-dev-badge is-on" data-field="state-on" hidden></span> ' +
                    '<button type="button" class="wpa-dev-btn is-primary" data-act="start"></button>' +
                    '<button type="button" class="wpa-dev-btn is-danger" data-act="stop" hidden></button>' +
                '</div>' +
                '<p class="wpa-dev-desc" data-field="desc"></p>' +
                '<p role="status" aria-live="polite" class="wpa-dev-msg" data-field="msg"></p>' +
                '<div data-field="list" hidden>' +
                    '<div class="wpa-dev-tools">' +
                        '<input type="search" class="wpa-dev-input" data-field="search">' +
                        '<button type="button" class="wpa-dev-btn" data-act="refresh"></button>' +
                        '<span data-field="count"></span>' +
                    '</div>' +
                    '<ul class="wpa-dev-tree" data-field="tree"></ul>' +
                    '<p data-field="empty" hidden></p>' +
                '</div>' +
            '</div>';

        var L = function (k, f) { return label(ctx, k, f); };
        var q = function (sel) { return root.querySelector(sel); };
        q('[data-field="title"]').textContent = L('title', '模板来源标记');
        q('[data-field="state-off"]').textContent = L('off', '未开启');
        q('[data-field="state-on"]').textContent = L('on', '已开启');
        q('[data-field="desc"]').textContent = L('desc', '');
        q('[data-act="start"]').textContent = L('start', '开启模板标记');
        q('[data-act="stop"]').textContent = L('stop', '关闭模板标记');
        q('[data-act="refresh"]').textContent = L('refresh', '重新扫描');
        q('[data-field="empty"]').textContent = L('empty', '没有匹配的模板');
        q('[data-field="search"]').placeholder = L('searchPlaceholder', '按模板路径或模块筛选');

        var message = q('[data-field="msg"]');
        var active = isActive();
        q('[data-field="state-on"]').hidden = !active;
        q('[data-field="state-off"]').hidden = active;
        q('[data-act="start"]').hidden = active;
        q('[data-act="stop"]').hidden = !active;

        function mountTree() {
            q('[data-field="list"]').hidden = false;
            var render = function () {
                if (!window.WelineTemplateInspector) {
                    return;
                }
                var stats = { refs: 0, files: new Set() };
                var keyword = q('[data-field="search"]').value.trim().toLowerCase();
                var items = window.WelineTemplateInspector.scan()
                    .map(function (entry) {
                        return buildRow(entry, keyword, stats, ctx, { message: message });
                    })
                    .filter(Boolean);
                var tree = q('[data-field="tree"]');
                tree.replaceChildren.apply(tree, items);
                q('[data-field="count"]').textContent = stats.refs + ' refs · ' + stats.files.size + ' files';
                q('[data-field="empty"]').hidden = items.length > 0;
            };
            q('[data-act="refresh"]').addEventListener('click', render, { signal: ctx.signal });
            q('[data-field="search"]').addEventListener('input', render, { signal: ctx.signal });
            render();
        }

        ['start', 'stop'].forEach(function (operation) {
            q('[data-act="' + operation + '"]').addEventListener('click', function (ev) {
                var btn = ev.currentTarget;
                btn.disabled = true;
                message.textContent = L('pending', '正在切换…');
                ctx.query(operation, {}).then(function (result) {
                    if (!result || result.success !== true) {
                        throw new Error((result && result.message) || L('failed', '切换失败'));
                    }
                    window.location.reload();
                }).catch(function (error) {
                    message.textContent = (error && error.message) || L('failed', '切换失败');
                    btn.disabled = false;
                });
            }, { signal: ctx.signal });
        });

        if (active && window.WelineTemplateInspector) {
            mountTree();
        } else if (active && !window.WelineTemplateInspector) {
            // 模板标记已开但查看器尚未加载时，由壳帮助加载静态查看器脚本。
            var src = (ctx.labels && ctx.labels.inspector_js) || '';
            if (src && typeof ctx.loadAsset === 'function') {
                ctx.loadAsset({ js: src }).then(mountTree).catch(function (e) { message.textContent = e.message; });
            }
        }
        return Promise.resolve();
    }

    window.WelinePanelRegistry.define(TAB_ID, {
        mount: mount,
        report: function () {
            return {
                contractVersion: 'weline-panel-developer/v1',
                command: 'weline-panel:developer',
                templateMarkerActive: isActive()
            };
        }
    });
})(window, document);
