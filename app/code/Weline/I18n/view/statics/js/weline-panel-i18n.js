/**
 * weline 面板「国际化」标签：开启 / 关闭店面在线翻译。
 */
(function (window, document) {
    'use strict';

    var TAB_ID = 'i18n';

    // 点译外壳只在会话有效的店面页输出，以它作为当前页的真实状态。
    function isInlineEditActive() {
        return !!document.querySelector('[data-w-component="i18n-inline-edit-shell"]');
    }

    function requestStart() {
        return window.Weline.load('api').then(function (api) {
            return api.resource('i18n_panel').startInlineEdit(
                { page_path: window.location.pathname + window.location.search },
                { keepBusinessResult: true, silent: true }
            );
        });
    }

    function mount() {
        var content = document.getElementById('dev-tool-content');
        var template = document.getElementById('weline-panel-i18n-template');
        if (!content || !template) {
            return;
        }

        var view = template.content.cloneNode(true);
        var start = view.querySelector('[data-i18n-panel-action="start"]');
        var stop = view.querySelector('[data-i18n-panel-action="stop"]');
        var message = view.querySelector('[data-i18n-panel-message]');
        var active = isInlineEditActive();

        view.querySelector('[data-i18n-panel-state="on"]').hidden = !active;
        view.querySelector('[data-i18n-panel-state="off"]').hidden = active;
        start.hidden = active;
        stop.hidden = !active;

        start.addEventListener('click', function () {
            start.disabled = true;
            message.textContent = message.dataset.pending;
            requestStart().then(function (result) {
                if (!result || result.success !== true || !result.jump_url) {
                    throw new Error((result && result.message) || message.dataset.failed);
                }
                message.textContent = result.message;
                if (result.new_window) {
                    window.open(result.jump_url, '_blank', 'noopener');
                    start.disabled = false;
                    return;
                }
                window.location.assign(result.jump_url);
            }).catch(function (error) {
                message.textContent = (error && error.message) || message.dataset.failed;
                start.disabled = false;
            });
        });

        stop.addEventListener('click', function () {
            stop.disabled = true;
            window.WelineI18nInlineEdit.exit();
        });

        content.replaceChildren(view);
    }

    window.DevToolPanelExtensionLoaders = window.DevToolPanelExtensionLoaders || {};
    if (typeof window.DevToolPanelRegisterExtensionTab === 'function') {
        window.DevToolPanelRegisterExtensionTab(TAB_ID, mount);
    } else {
        window.DevToolPanelExtensionLoaders[TAB_ID] = mount;
    }
})(window, document);
