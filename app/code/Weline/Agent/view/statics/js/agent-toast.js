/**
 * Weline_Agent 共享轻提示组件（agent-toast.js）
 *
 * 替代原生 alert()：非阻塞、可复制正文、自动消隐。
 * BUG-03 立法（2026-11-28 验收）：原生 alert 阻塞线程、正文不可复制，
 * 流程体检/导出/运行报错等长文本场景用户无法摘取关键信息。
 *
 * 用法：
 *   agentToast.show('保存失败：网络错误')               // 默认 error，4.5s
 *   agentToast.show('已复制到剪贴板', 'success')        // 3s
 *   agentToast.show('长文本…', 'error', { sticky: true })  // 不自动消隐
 *   agentToast.error(e)                               // Error/字符串便捷入口
 *
 * 样式内置注入（避免每端再挂一份 CSS 文件）；多模块页面共用单例。
 */
(function () {
    'use strict';
    if (window.agentToast) return;

    var CONTAINER_ID = 'agent-toast-root';

    function injectStyle() {
        if (document.getElementById('agent-toast-style')) return;
        var st = document.createElement('style');
        st.id = 'agent-toast-style';
        st.textContent = [
            '#' + CONTAINER_ID + '{position:fixed;right:16px;bottom:16px;z-index:99999;display:flex;flex-direction:column;gap:8px;max-width:min(420px,calc(100vw - 32px));pointer-events:none}',
            '.at-toast{pointer-events:auto;display:flex;gap:10px;align-items:flex-start;padding:10px 12px;border-radius:10px;font-size:13px;line-height:1.55;color:#ece9e4;background:#2d2b28;border:1px solid #3a3733;box-shadow:0 8px 28px rgba(0,0,0,.45);animation:at-in .18s ease-out;user-select:text}',
            '.at-toast.at-error{border-color:#7a3b32;background:#332722}',
            '.at-toast.at-success{border-color:#3d6b4f;background:#243528}',
            '.at-toast.at-info{border-color:#4d5566;background:#272c36}',
            '.at-body{flex:1;min-width:0;white-space:pre-wrap;word-break:break-word;cursor:text;max-height:40vh;overflow:auto}',
            '.at-icon{flex:none;margin-top:1px}',
            '.at-close{flex:none;border:0;background:none;color:#9a958c;cursor:pointer;font-size:14px;padding:0 2px;line-height:1}',
            '.at-close:hover{color:#ece9e4}',
            '@keyframes at-in{from{opacity:0;transform:translateY(6px)}to{opacity:1;transform:none}}'
        ].join('\n');
        document.head.appendChild(st);
    }

    function container() {
        var c = document.getElementById(CONTAINER_ID);
        if (!c) {
            c = document.createElement('div');
            c.id = CONTAINER_ID;
            c.setAttribute('role', 'status');
            document.body.appendChild(c);
        }
        return c;
    }

    var ICONS = { error: '⚠', success: '✓', info: 'ℹ' };

    function show(message, type, opts) {
        opts = opts || {};
        type = ICONS[type] ? type : 'error';
        injectStyle();
        var toast = document.createElement('div');
        toast.className = 'at-toast at-' + type;
        var icon = document.createElement('span');
        icon.className = 'at-icon';
        icon.textContent = ICONS[type];
        var body = document.createElement('div');
        body.className = 'at-body';
        body.textContent = String(message == null ? '' : message);
        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'at-close';
        close.textContent = '×';
        close.setAttribute('aria-label', 'close');
        close.addEventListener('click', function () { dismiss(); });
        toast.appendChild(icon);
        toast.appendChild(body);
        toast.appendChild(close);
        container().appendChild(toast);

        var timer = null;
        function dismiss() {
            if (timer) clearTimeout(timer);
            if (toast.parentNode) toast.parentNode.removeChild(toast);
        }
        var ms = opts.sticky ? 0 : (opts.ms || (type === 'error' ? 6000 : 3000));
        if (ms > 0) timer = setTimeout(dismiss, ms);
        // 同屏最多叠 5 条，老的先退
        var all = container().querySelectorAll('.at-toast');
        while (all.length > 5) {
            all[0].parentNode.removeChild(all[0]);
            all = container().querySelectorAll('.at-toast');
        }
        return dismiss;
    }

    window.agentToast = {
        show: show,
        error: function (e, opts) {
            var msg = (e && e.message) ? e.message : String(e == null ? '未知错误' : e);
            return show(msg, 'error', opts);
        },
        success: function (msg, opts) { return show(msg, 'success', opts); },
        info: function (msg, opts) { return show(msg, 'info', opts); },
    };

    /* ================================================================
     * BUG-42：agentConfirm/agentPrompt —— 替代原生 confirm()/prompt() 的共享组件
     * 原生 confirm 阻塞线程、样式穿越系统级、正文不可复制；
     * 与 toast 同族内联样式，三模块（chat/flow/team）共用单例。
     * 用法：
     *   agentConfirm('确定删除？', function () { ... })            // 回调式
     *   agentConfirm('确定删除？').then(function (ok) { ... })     // Promise 式
     *   agentPrompt('粘贴链接：', '', function (text) { ... })     // 取消回调 null
     * ================================================================ */
    function injectDialogStyle() {
        injectStyle();
        if (document.getElementById('agent-dialog-style')) return;
        var st = document.createElement('style');
        st.id = 'agent-dialog-style';
        st.textContent = [
            '.ad-mask{position:fixed;inset:0;z-index:99998;background:rgba(0,0,0,.45);display:flex;align-items:center;justify-content:center;animation:at-in .15s ease-out}',
            '.ad-box{width:min(400px,calc(100vw - 48px));background:#2d2b28;border:1px solid #3a3733;border-radius:12px;box-shadow:0 12px 40px rgba(0,0,0,.5);padding:16px;color:#ece9e4}',
            '.ad-title{font-size:14px;font-weight:600;margin-bottom:10px}',
            '.ad-body{font-size:13px;line-height:1.6;white-space:pre-wrap;word-break:break-word;color:#c9c4bb;margin-bottom:14px;user-select:text;max-height:40vh;overflow:auto}',
            '.ad-input{width:100%;box-sizing:border-box;background:#232120;border:1px solid #3a3733;border-radius:8px;color:#ece9e4;padding:8px 10px;font-size:13px;margin-bottom:14px;font-family:inherit}',
            '.ad-input:focus{outline:none;border-color:#8a6d3b}',
            '.ad-foot{display:flex;justify-content:flex-end;gap:8px}',
            '.ad-btn{padding:6px 16px;border-radius:8px;border:1px solid #3a3733;background:transparent;color:#c9c4bb;cursor:pointer;font-size:13px;font-family:inherit}',
            '.ad-btn:hover{border-color:#55503f;color:#ece9e4}',
            '.ad-btn-danger{background:#c0564a;border-color:#c0564a;color:#fff}',
            '.ad-btn-danger:hover{background:#d06155;border-color:#d06155;color:#fff}',
            '.ad-btn-primary{background:#8a6d3b;border-color:#8a6d3b;color:#fff}',
            '.ad-btn-primary:hover{background:#9a7d47;border-color:#9a7d47;color:#fff}'
        ].join('\n');
        document.head.appendChild(st);
    }

    function dialog(opts) {
        injectDialogStyle();
        var old = document.getElementById('agent-dialog-mask');
        if (old) old.remove();
        var mask = document.createElement('div');
        mask.className = 'ad-mask';
        mask.id = 'agent-dialog-mask';
        var box = document.createElement('div');
        box.className = 'ad-box';
        var title = document.createElement('div');
        title.className = 'ad-title';
        title.textContent = opts.title || '确认操作';
        box.appendChild(title);
        var body = document.createElement('div');
        body.className = 'ad-body';
        body.textContent = opts.message || '';
        box.appendChild(body);
        var input = null;
        if (opts.input) {
            input = document.createElement(opts.multiline ? 'textarea' : 'input');
            input.className = 'ad-input';
            input.value = opts.value || '';
            if (opts.multiline) input.rows = 3;
            box.appendChild(input);
        }
        var foot = document.createElement('div');
        foot.className = 'ad-foot';
        var cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'ad-btn';
        cancel.textContent = opts.cancelText || '取消';
        var ok = document.createElement('button');
        ok.type = 'button';
        ok.className = 'ad-btn ' + (opts.danger ? 'ad-btn-danger' : 'ad-btn-primary');
        ok.textContent = opts.okText || '确定';
        foot.appendChild(cancel);
        foot.appendChild(ok);
        box.appendChild(foot);
        mask.appendChild(box);
        document.body.appendChild(mask);

        var settled = false;
        function close(result) {
            if (settled) return;
            settled = true;
            if (mask.parentNode) mask.parentNode.removeChild(mask);
            document.removeEventListener('keydown', onKey, true);
            opts.onClose(result);
        }
        function onKey(e) {
            if (e.key === 'Escape') { e.stopPropagation(); close(null); }
            if (e.key === 'Enter' && opts.input && !opts.multiline) { e.stopPropagation(); close(input.value); }
        }
        document.addEventListener('keydown', onKey, true);
        cancel.addEventListener('click', function () { close(null); });
        mask.addEventListener('click', function (e) { if (e.target === mask) close(null); });
        ok.addEventListener('click', function () { close(opts.input ? input.value : true); });
        if (input) { input.focus(); input.select(); }
        return close;
    }

    /* 回调 + Promise 双形态；取消/ESC/点外 = null/false */
    window.agentConfirm = function (message, onOk, options) {
        options = options || {};
        var danger = options.danger !== false; // 默认按破坏性操作渲染红色确定键
        var promise = new Promise(function (resolve) {
            dialog({
                title: options.title || '确认操作',
                message: message,
                danger: danger,
                okText: options.okText,
                cancelText: options.cancelText,
                onClose: function (result) {
                    resolve(result === true);
                    if (result === true && typeof onOk === 'function') onOk();
                },
            });
        });
        return promise;
    };

    window.agentPrompt = function (message, defaultValue, onDone, options) {
        options = options || {};
        var promise = new Promise(function (resolve) {
            dialog({
                title: options.title || '输入',
                message: message,
                input: true,
                multiline: !!options.multiline,
                value: defaultValue || '',
                danger: false,
                okText: options.okText || '确定',
                onClose: function (result) {
                    resolve(typeof result === 'string' ? result : null);
                    if (typeof onDone === 'function') onDone(typeof result === 'string' ? result : null);
                },
            });
        });
        return promise;
    };
})();
