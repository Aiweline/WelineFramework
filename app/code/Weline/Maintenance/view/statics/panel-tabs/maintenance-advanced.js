/**
 * weline 面板「高级维护」bundle：同时提供一级说明页与「维护页」二级子页。
 * 二级 Tab 导航条由面板壳统一渲染。
 */
(function (window, document) {
    'use strict';

    var PARENT_TAB_ID = 'maintenance-advanced';
    var PREVIEW_TAB_ID = 'maintenance-preview';
    var cleanups = {};

    function label(labels, key, fallback) {
        return labels && labels[key] ? String(labels[key]) : fallback;
    }

    function mountAdvanced(root, ctx) {
        ctx = ctx || {};
        var section = document.createElement('div');
        section.className = 'maintenance-advanced-panel';

        var hint = document.createElement('p');
        hint.className = 'maintenance-advanced-panel__hint';
        hint.textContent = label(ctx.labels, 'description', '选择下方子项查看维护页或中继工具');

        section.appendChild(hint);
        root.replaceChildren(section);

        cleanups[PARENT_TAB_ID] = function () {
            if (section.parentNode === root) {
                root.removeChild(section);
            }
        };
    }

    function mountPreview(root, ctx) {
        ctx = ctx || {};
        var labels = ctx.labels || {};
        var disposed = false;

        var wrap = document.createElement('div');
        wrap.className = 'maintenance-advanced-links';

        var note = document.createElement('p');
        note.className = 'maintenance-advanced-links__note';
        note.textContent = label(labels, 'loading', '正在加载预览地址…');

        var actions = document.createElement('div');
        actions.className = 'maintenance-advanced-links__actions';

        var openHtml = document.createElement('a');
        openHtml.className = 'maintenance-advanced-links__btn';
        openHtml.target = '_blank';
        openHtml.rel = 'noopener noreferrer';
        openHtml.textContent = label(labels, 'openHtml', '打开维护页预览');

        var openJson = document.createElement('a');
        openJson.className = 'maintenance-advanced-links__btn maintenance-advanced-links__btn--secondary';
        openJson.target = '_blank';
        openJson.rel = 'noopener noreferrer';
        openJson.textContent = label(labels, 'openJson', '打开 JSON 预览');

        actions.appendChild(openHtml);
        actions.appendChild(openJson);
        wrap.appendChild(note);
        wrap.appendChild(actions);
        root.replaceChildren(wrap);

        function applyInfo(info) {
            if (disposed || (ctx.signal && ctx.signal.aborted)) {
                return;
            }
            if (!info || info.success !== true) {
                note.textContent = (info && info.message) || label(labels, 'loadFailed', '预览地址加载失败，请稍后重试');
                openHtml.removeAttribute('href');
                openJson.removeAttribute('href');
                return;
            }
            note.textContent = info.note || label(labels, 'note', '开发预览：此地址仅在 DEV 环境可用。点击下方链接在新标签页查看维护页，可在预览页内切换语言。');
            if (info.preview_url) {
                openHtml.setAttribute('href', String(info.preview_url));
            }
            if (info.preview_api_url) {
                openJson.setAttribute('href', String(info.preview_api_url));
            }
            if (info.open_html_label) {
                openHtml.textContent = String(info.open_html_label);
            }
            if (info.open_json_label) {
                openJson.textContent = String(info.open_json_label);
            }
        }

        Promise.resolve(ctx.query('previewInfo', {})).then(applyInfo, function (error) {
            if (disposed || (ctx.signal && ctx.signal.aborted)) {
                return;
            }
            note.textContent = (error && error.message) || label(labels, 'loadFailed', '预览地址加载失败，请稍后重试');
            openHtml.removeAttribute('href');
            openJson.removeAttribute('href');
        });

        cleanups[PREVIEW_TAB_ID] = function () {
            disposed = true;
            if (wrap.parentNode === root) {
                root.removeChild(wrap);
            }
        };
    }

    function makeUnmount(tabId) {
        return function () {
            var fn = cleanups[tabId];
            delete cleanups[tabId];
            if (typeof fn === 'function') {
                fn();
            }
        };
    }

    if (window.WelinePanelRegistry && typeof window.WelinePanelRegistry.define === 'function') {
        window.WelinePanelRegistry.define(PARENT_TAB_ID, {
            mount: mountAdvanced,
            unmount: makeUnmount(PARENT_TAB_ID)
        });
        window.WelinePanelRegistry.define(PREVIEW_TAB_ID, {
            mount: mountPreview,
            unmount: makeUnmount(PREVIEW_TAB_ID)
        });
    }
})(window, document);
