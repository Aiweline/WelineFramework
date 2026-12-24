/**
 * weline 面板「开发者」标签：开关模板来源标记，并列出本页模板的嵌套关系。
 */
(function (window, document) {
    'use strict';

    var TAB_ID = 'developer';

    // 查看器脚本只在标记生效的页面输出，以它作为当前页的真实状态。
    function isActive() {
        return !!document.querySelector('script[data-weline-template-inspector]');
    }

    function request(operation) {
        return window.Weline.load('api').then(function (api) {
            return api.resource('template_inspector')[operation]({}, { keepBusinessResult: true, silent: true });
        });
    }

    function matches(entry, keyword) {
        return [entry.path, entry.module, entry.hook].join('\n').toLowerCase().indexOf(keyword) !== -1;
    }

    function buildRow(entry, keyword, stats, message) {
        // 父级命中时保留全部子级，否则只保留命中的分支。
        var selfMatched = keyword === '' || matches(entry, keyword);
        var children = entry.children.map(function (child) {
            return buildRow(child, selfMatched ? '' : keyword, stats, message);
        }).filter(Boolean);
        if (!selfMatched && children.length === 0) {
            return null;
        }
        stats.refs += 1;
        stats.files.add(entry.path);

        var inspector = window.WelineTemplateInspector;
        var row = document.getElementById('weline-panel-developer-row').content.cloneNode(true).firstElementChild;
        var locate = row.querySelector('.weline-panel-developer__locate');
        var visible = inspector.isVisible(entry);
        row.querySelector('[data-row-kind]').textContent = entry.kindLabel;
        row.querySelector('[data-row-path]').textContent = entry.path;
        row.querySelector('[data-row-module]').textContent = entry.hook || entry.module;
        row.querySelector('[data-row-hidden]').hidden = visible;
        locate.disabled = !visible;
        locate.addEventListener('click', function () {
            // 面板会盖住页面，先收起再定位。
            window.DevToolPanel.toggle();
            inspector.locate(entry);
        });
        row.querySelector('[data-row-copy]').addEventListener('click', function () {
            inspector.copy(entry.path).then(function () {
                message.textContent = message.dataset.copied + ' ' + entry.path;
            }, function () {
                message.textContent = message.dataset.copyFailed;
            });
        });
        var list = row.querySelector('ul');
        if (children.length === 0) {
            list.remove();
        } else {
            list.append.apply(list, children);
        }

        return row;
    }

    function mountTree(view, message) {
        var search = view.querySelector('[data-developer-search]');
        var tree = view.querySelector('[data-developer-tree]');
        var count = view.querySelector('[data-developer-count]');
        var empty = view.querySelector('[data-developer-empty]');

        function render() {
            var stats = { refs: 0, files: new Set() };
            var keyword = search.value.trim().toLowerCase();
            var rows = window.WelineTemplateInspector.scan().map(function (entry) {
                return buildRow(entry, keyword, stats, message);
            }).filter(Boolean);
            tree.replaceChildren.apply(tree, rows);
            count.textContent = stats.refs + ' ' + count.dataset.refs + ' · ' + stats.files.size + ' ' + count.dataset.files;
            empty.hidden = rows.length > 0;
        }

        view.querySelector('[data-developer-list]').hidden = false;
        view.querySelector('[data-developer-action="refresh"]').addEventListener('click', render);
        search.addEventListener('input', render);
        render();
    }

    function mount() {
        var content = document.getElementById('dev-tool-content');
        var template = document.getElementById('weline-panel-developer-template');
        if (!content || !template) {
            return;
        }

        var view = template.content.cloneNode(true).firstElementChild;
        var message = view.querySelector('[data-developer-message]');
        var active = isActive();
        view.querySelector('[data-developer-state="on"]').hidden = !active;
        view.querySelector('[data-developer-state="off"]').hidden = active;

        ['start', 'stop'].forEach(function (operation) {
            var button = view.querySelector('[data-developer-action="' + operation + '"]');
            button.hidden = (operation === 'stop') !== active;
            button.addEventListener('click', function () {
                button.disabled = true;
                message.textContent = message.dataset.pending;
                request(operation).then(function (result) {
                    if (!result || result.success !== true) {
                        throw new Error((result && result.message) || message.dataset.failed);
                    }
                    window.location.reload();
                }).catch(function (error) {
                    message.textContent = (error && error.message) || message.dataset.failed;
                    button.disabled = false;
                });
            });
        });

        content.replaceChildren(view);
        if (active && window.WelineTemplateInspector) {
            mountTree(view, message);
        }
    }

    window.DevToolPanelExtensionLoaders = window.DevToolPanelExtensionLoaders || {};
    if (typeof window.DevToolPanelRegisterExtensionTab === 'function') {
        window.DevToolPanelRegisterExtensionTab(TAB_ID, mount);
    } else {
        window.DevToolPanelExtensionLoaders[TAB_ID] = mount;
    }
})(window, document);
