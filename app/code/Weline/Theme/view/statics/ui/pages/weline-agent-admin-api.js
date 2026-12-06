/* Weline UI source: js/agent-admin-api.js */
/**
 * Agent admin BinQuery helper — Weline.Api.resource('agent') only.
 */
(function (global) {
    'use strict';

    // BUG-63：BackendToast 属于 backend-components.js——该文件在 UI 2.0 后台被禁用
    // （AdminViewContractsTest forbidden 清单），恒 undefined，toast 曾全线静默退 console。
    // 原生 Weline.UI.toast（weline-ui.js，type=module）才是 UI 2.0 后台真身，必须首选。
    function toast(type, message) {
        var uiToast = global.Weline && global.Weline.UI ? global.Weline.UI.toast : null;
        if (uiToast && typeof uiToast[type] === 'function') {
            uiToast[type](message);
            return;
        }
        if (uiToast && typeof uiToast.info === 'function') {
            uiToast.info(message);
            return;
        }
        if (global.BackendToast && typeof global.BackendToast[type] === 'function') {
            global.BackendToast[type](message);
            return;
        }
        if (global.BackendToast && typeof global.BackendToast.info === 'function') {
            global.BackendToast.info(message);
            return;
        }
        console.log('[agent-admin][' + type + ']', message);
    }

    function getAgentApi() {
        if (!global.Weline || !global.Weline.Api || typeof global.Weline.Api.resource !== 'function') {
            return Promise.reject(new Error('Weline.Api.resource 不可用'));
        }
        return Promise.resolve(global.Weline.Api.resource('agent'));
    }

    /** Write ops that declare a single `payload` map in the QueryProvider descriptor. */
    var PAYLOAD_OPS = {
        saveRole: true,
        suggestRole: true,
        saveSchedule: true
    };

    function normalizeParams(operation, params) {
        var body = params && typeof params === 'object' ? params : {};
        if (!PAYLOAD_OPS[operation]) {
            return body;
        }
        if (Object.prototype.hasOwnProperty.call(body, 'payload') && body.payload && typeof body.payload === 'object') {
            return body;
        }
        return { payload: body };
    }

    function call(operation, params, options) {
        return getAgentApi().then(function (api) {
            if (!api || typeof api[operation] !== 'function') {
                throw new Error('智能体接口不可用：' + operation);
            }
            return api[operation](normalizeParams(operation, params), options && typeof options === 'object' ? options : {});
        });
    }

    function unwrap(result) {
        if (result && typeof result === 'object' && Object.prototype.hasOwnProperty.call(result, 'data')
            && result.data && typeof result.data === 'object'
            && Object.prototype.hasOwnProperty.call(result.data, 'success')) {
            return result.data;
        }
        return result;
    }

    // BUG-67：操作成功后立即 window.location.reload() 会把刚弹出的 toast 吞掉——
    // 用户看不见结果反馈（R35 验收实证）。sessionStorage 接力：reload 前寄存，
    // 下一页绑定阶段 drain 重放，反馈跨刷新存活。
    var RELOAD_TOAST_KEY = 'weline-agent-admin-reload-toast';
    function queueReloadToast(type, message) {
        try {
            global.sessionStorage.setItem(RELOAD_TOAST_KEY, JSON.stringify({ type: type, message: String(message || '') }));
        } catch (e) {}
    }
    function drainReloadToast() {
        try {
            var raw = global.sessionStorage.getItem(RELOAD_TOAST_KEY);
            if (!raw) return;
            global.sessionStorage.removeItem(RELOAD_TOAST_KEY);
            var data = JSON.parse(raw);
            if (data && data.message) toast(data.type || 'info', data.message);
        } catch (e) {}
    }

    /* 破坏性/状态翻转操作的人话确认文案：无确认即裸写是误触数据损失通道。
       deleteSession 实测一击即删（R31 验收探针曾因此误删会话#2）。 */
    var CONFIRM_OPS = {
        deleteSession: { danger: true, text: '确定删除该会话吗？删除后不可恢复。' },
        archiveSession: { danger: false, text: '确定归档该会话吗？归档后不再出现在活跃列表。' },
        deleteRole: { danger: true, text: '确定删除该角色吗？删除后不可恢复，其历史会话保留但无法再以该身份对话。' },
        toggleRole: { danger: false, text: '确定切换该角色的启用/停用状态吗？' },
        toggleSkill: { danger: false, text: '确定切换该技能的启用/停用状态吗？' },
        toggleSchedule: { danger: false, text: '确定切换该调度的启用/停用状态吗？' },
        deleteSchedule: { danger: true, text: '确定删除该调度吗？删除后不可恢复，其历史执行日志保留。' },
        runSchedule: { danger: false, text: '确定立即运行该调度吗？' },
        toggleMemoryNode: { danger: false, text: '确定切换该记忆节点的归档/恢复状态吗？归档后智能体将不再引用它。' },
        toggleKnowledgeChunk: { danger: false, text: '确定切换该知识块的归档/恢复状态吗？归档后检索不再命中它。' },
        setDeliverableStatus: { danger: false, text: '确定变更该交付物的状态吗？' }
    };

    function ensureConfirmStyles() {
        if (document.getElementById('waa-confirm-style')) return;
        var style = document.createElement('style');
        style.id = 'waa-confirm-style';
        style.textContent =
            '.waa-mask{position:fixed;inset:0;z-index:10050;background:rgba(15,23,42,.42);display:flex;align-items:center;justify-content:center;}' +
            '.waa-box{background:#fff;border-radius:12px;box-shadow:0 18px 50px rgba(15,23,42,.28);width:min(420px,calc(100vw - 48px));padding:20px 20px 16px;}' +
            '.waa-msg{font-size:14px;line-height:1.7;color:#212529;word-break:break-word;user-select:text;}' +
            '.waa-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:18px;}' +
            '.waa-btn{min-height:32px;padding:0 16px;border-radius:8px;border:1px solid #dee2e6;background:#fff;color:#212529;font-size:13px;cursor:pointer;}' +
            '.waa-btn-danger{background:#b91c1c;border-color:#b91c1c;color:#fff;}' +
            '.waa-btn-primary{background:#4f46e5;border-color:#4f46e5;color:#fff;}' +
            /* BUG-269 补刀：审批/删除高危决策按钮移动端 tap target。
               本注入串是无层 <style>——无层规则天然压过所有 @layer 规则，
               agent-admin.css 的 layer 内补偿永远赢不了，必须改注入本体：
               粗指针闸内 32→36px 指尖下限，桌面细指针零影响。 */
            '@media(pointer:coarse){.waa-btn{min-height:36px}}';
        document.head.appendChild(style);
    }

    /** 非阻塞确认弹层：Promise<boolean>，ESC/点外/取消=false，Enter=true。 */
    function confirmOp(message, danger) {
        return new Promise(function (resolve) {
            ensureConfirmStyles();
            var mask = document.createElement('div');
            mask.className = 'waa-mask';
            mask.innerHTML =
                '<div class="waa-box" role="dialog" aria-modal="true">' +
                '<div class="waa-msg"></div>' +
                '<div class="waa-actions">' +
                '<button type="button" class="waa-btn waa-cancel">取消</button>' +
                '<button type="button" class="waa-btn ' + (danger ? 'waa-btn-danger' : 'waa-btn-primary') + ' waa-ok">确定</button>' +
                '</div></div>';
            mask.querySelector('.waa-msg').textContent = message;
            var done = function (val) {
                document.removeEventListener('keydown', onKey, true);
                if (mask.parentNode) mask.parentNode.removeChild(mask);
                resolve(val);
            };
            var onKey = function (e) {
                if (e.key === 'Escape') { e.preventDefault(); done(false); }
                if (e.key === 'Enter') { e.preventDefault(); done(true); }
            };
            document.addEventListener('keydown', onKey, true);
            mask.addEventListener('click', function (e) { if (e.target === mask) done(false); });
            mask.querySelector('.waa-cancel').addEventListener('click', function () { done(false); });
            mask.querySelector('.waa-ok').addEventListener('click', function () { done(true); });
            document.body.appendChild(mask);
            var ok = mask.querySelector('.waa-ok');
            if (ok && ok.focus) ok.focus();
        });
    }

    global.WelineAgentAdmin = {
        toast: toast,
        getAgentApi: getAgentApi,
        call: call,
        unwrap: unwrap,
        confirmOp: confirmOp,
        bindListingActions: function (root) {
            var scope = root && root.querySelectorAll ? root : document;
            // BUG-55：后台原生 onsubmit confirm() 歼灭（BUG-42 前台同族病灶）——
            // 原生 confirm 阻塞线程+系统样式+正文不可复制。提取文案剥除 inline handler，
            // 改走 confirmOp 人话弹层，确认后才放行真实提交。
            scope.querySelectorAll('form[onsubmit]').forEach(function (form) {
                var handler = form.getAttribute('onsubmit') || '';
                if (handler.indexOf('confirm(') === -1) return;
                if (form.getAttribute('data-agent-confirm-bound') === '1') return;
                form.setAttribute('data-agent-confirm-bound', '1');
                var match = handler.match(/confirm\('([^']*)'\)/) || handler.match(/confirm\("([^"]*)"\)/);
                var text = match && match[1] ? match[1] : '确认执行该操作吗？';
                form.removeAttribute('onsubmit');
                form.addEventListener('submit', function (event) {
                    if (form.getAttribute('data-agent-confirmed') === '1') {
                        form.removeAttribute('data-agent-confirmed');
                        return;
                    }
                    event.preventDefault();
                    var danger = !!form.querySelector('button[data-tone=danger]');
                    confirmOp(text, danger).then(function (ok) {
                        if (!ok) return;
                        if (typeof form.submit === 'function') {
                            form.submit();
                        }
                    });
                });
            });
            scope.querySelectorAll('[data-agent-op]').forEach(function (btn) {
                if (btn.getAttribute('data-agent-bound') === '1') return;
                btn.setAttribute('data-agent-bound', '1');
                btn.addEventListener('click', function () {
                    var op = btn.getAttribute('data-agent-op') || '';
                    var id = parseInt(btn.getAttribute('data-agent-id') || '0', 10) || 0;
                    if (!op || id <= 0) return;
                    var proceed = function () {
                        btn.disabled = true;
                        var opParams = { id: id };
                        var opStatus = btn.getAttribute('data-agent-status');
                        if (opStatus) opParams.status = opStatus;
                        call(op, opParams).then(function (raw) {
                            var data = unwrap(raw);
                            if (!data || !data.success) {
                                throw new Error((data && data.msg) || '操作失败');
                            }
                            queueReloadToast('success', data.msg || '操作成功');
                            window.location.reload();
                        }).catch(function (error) {
                            toast('error', error && error.message ? error.message : '操作失败');
                            btn.disabled = false;
                        });
                    };
                    var conf = CONFIRM_OPS[op];
                    if (conf) {
                        confirmOp(btn.getAttribute('data-agent-confirm') || conf.text, conf.danger).then(function (ok) {
                            if (ok) proceed();
                        });
                    } else {
                        proceed();
                    }
                });
            });
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            drainReloadToast();
            if (global.WelineAgentAdmin) global.WelineAgentAdmin.bindListingActions(document);
        });
    } else if (global.WelineAgentAdmin) {
        drainReloadToast();
        global.WelineAgentAdmin.bindListingActions(document);
    }
})(window);
