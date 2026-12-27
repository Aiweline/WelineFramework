/**
 * weline 面板「国际化」标签 bundle：开启 / 关闭店面在线翻译。
 */
(function (window, document) {
    'use strict';

    var TAB_ID = 'i18n';
    var SS_KEYS = [
        'weline_i18n_inline_pierce',
        'weline_i18n_inline_flag',
        'weline_i18n_inline_fab_pos',
        'weline_i18n_inline_fab_collapsed'
    ];

    var cleanupCurrent = null;

    function label(labels, key, fallback) {
        return labels && labels[key] ? String(labels[key]) : fallback;
    }

    function isInlineEditActive() {
        return !!document.querySelector('[data-w-component="i18n-inline-edit-shell"]');
    }

    function clearInlineSessionState() {
        try {
            SS_KEYS.forEach(function (key) {
                window.sessionStorage.removeItem(key);
            });
        } catch (e) {}
    }

    function mount(root, ctx) {
        ctx = ctx || {};
        var labels = ctx.labels || {};
        var disposed = false;

        var section = document.createElement('section');
        section.className = 'weline-panel-i18n';

        var head = document.createElement('div');
        head.className = 'weline-panel-i18n__head';

        var heading = document.createElement('strong');
        heading.textContent = label(labels, 'title', '在线翻译');

        var offBadge = document.createElement('span');
        offBadge.className = 'w-badge';
        offBadge.setAttribute('data-tone', 'neutral');
        offBadge.textContent = label(labels, 'stateOff', '未开启');

        var onBadge = document.createElement('span');
        onBadge.className = 'w-badge';
        onBadge.setAttribute('data-tone', 'success');
        onBadge.textContent = label(labels, 'stateOn', '已开启');

        head.appendChild(heading);
        head.appendChild(offBadge);
        head.appendChild(onBadge);

        var desc = document.createElement('p');
        desc.textContent = label(labels, 'description', '开启后，页面词条旁会出现书本图标，点击即可直接修改译文。在后台页面开启时，会打开默认店面。');

        var startBtn = document.createElement('button');
        startBtn.type = 'button';
        startBtn.className = 'w-button';
        startBtn.setAttribute('data-tone', 'primary');
        startBtn.setAttribute('data-i18n-panel-action', 'start');
        startBtn.textContent = label(labels, 'start', '开启在线翻译');

        var stopBtn = document.createElement('button');
        stopBtn.type = 'button';
        stopBtn.className = 'w-button';
        stopBtn.setAttribute('data-tone', 'danger');
        stopBtn.setAttribute('data-variant', 'outline');
        stopBtn.setAttribute('data-i18n-panel-action', 'stop');
        stopBtn.textContent = label(labels, 'stop', '关闭在线翻译');

        var message = document.createElement('p');
        message.className = 'weline-panel-i18n__message';
        message.setAttribute('role', 'status');
        message.setAttribute('aria-live', 'polite');

        section.appendChild(head);
        section.appendChild(desc);
        section.appendChild(startBtn);
        section.appendChild(stopBtn);
        section.appendChild(message);

        var active = isInlineEditActive();
        offBadge.hidden = active;
        onBadge.hidden = !active;
        startBtn.hidden = active;
        stopBtn.hidden = !active;

        function onStart() {
            startBtn.disabled = true;
            message.textContent = label(labels, 'starting', '正在开启在线翻译…');
            Promise.resolve(ctx.query('start', {
                page_path: window.location.pathname + window.location.search
            })).then(function (result) {
                if (disposed) {
                    return;
                }
                if (!result || result.success !== true || !result.jump_url) {
                    throw new Error((result && result.message) || label(labels, 'startFailed', '开启在线翻译失败，请重试'));
                }
                message.textContent = result.message || '';
                if (result.new_window) {
                    window.open(result.jump_url, '_blank', 'noopener');
                    startBtn.disabled = false;
                    return;
                }
                window.location.assign(result.jump_url);
            }).catch(function (error) {
                if (disposed) {
                    return;
                }
                message.textContent = (error && error.message) || label(labels, 'startFailed', '开启在线翻译失败，请重试');
                startBtn.disabled = false;
            });
        }

        function onStop() {
            stopBtn.disabled = true;
            message.textContent = label(labels, 'stopping', '正在关闭在线翻译…');
            var finish = function () {
                clearInlineSessionState();
                window.location.assign(window.location.pathname);
            };
            Promise.resolve(ctx.query('stop', {})).then(finish, finish);
        }

        startBtn.addEventListener('click', onStart);
        stopBtn.addEventListener('click', onStop);

        root.replaceChildren(section);

        cleanupCurrent = function () {
            disposed = true;
            startBtn.removeEventListener('click', onStart);
            stopBtn.removeEventListener('click', onStop);
            if (section.parentNode === root) {
                root.removeChild(section);
            }
        };
    }

    function unmount() {
        if (typeof cleanupCurrent === 'function') {
            var fn = cleanupCurrent;
            cleanupCurrent = null;
            fn();
        }
    }

    if (window.WelinePanelRegistry && typeof window.WelinePanelRegistry.define === 'function') {
        window.WelinePanelRegistry.define(TAB_ID, {
            mount: mount,
            unmount: unmount
        });
    }
})(window, document);
