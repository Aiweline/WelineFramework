/**
 * Weline Agent Chat · PM 体验优化覆盖层（行为侧）
 *
 * 不修改原 agent-chat.js。本文件独立加载，通过 MutationObserver 与
 * DOM hook 为现有页面叠加体验层：
 *
 *   1. 首条用户消息出现时，给欢迎卡加 .ac-welcome-mini 压缩类（CSS 已是
 *      终态：标题缩为单行，副标/chips/hint 隐藏）。
 *   2. 左侧会话列表扫描，把"来自下级…汇报"型系统/协作会话打上
 *      .ac-session-collab 类（视觉降噪，hover 恢复）。
 *   3. 任务面板扫描，把"[巡检"开头或 prompt 含"巡检回执/巡检汇报"的任务
 *      打上 .ac-task-patrol 类。
 *   4. 顶栏 ask/plan/code chip 补中文 tooltip（解释每档含义）。
 *   5. 会话 sid badge 加 title 提示。
 *
 * 设计原则：
 *   - 不劫持/不覆盖原逻辑，只追加 class 与 title 这类纯视图元数据。
 *   - 失败静默：任何一步出错都不会破坏原聊天页。
 *   - 可卸载：删除本文件 + 对应 <script> 引入即可恢复原状。
 */
(function () {
    'use strict';

    var LOG_PREFIX = '[pm-polish]';

    function safe(fn) {
        try { fn(); } catch (e) {
            if (window.console && console.debug) console.debug(LOG_PREFIX, e);
        }
    }

    /* ---------- 1. 欢迎卡片压缩 ---------- */
    function patchWelcome() {
        var col = document.getElementById('agentCol');
        var welcome = document.getElementById('agentWelcome');
        if (!col || !welcome) return;

        function check() {
            // 当 col 内除了 welcome 之外还有任何用户/AI 消息节点 → 加 mini 类
            var hasMsg = false;
            for (var i = 0; i < col.children.length; i++) {
                var node = col.children[i];
                if (node === welcome) continue;
                if (node.classList && (
                    node.classList.contains('ac-msg') ||
                    node.classList.contains('ac-msg-user') ||
                    node.classList.contains('ac-msg-assistant') ||
                    node.classList.contains('ac-msg-system')
                )) { hasMsg = true; break; }
                // 兜底：非空 div 也算（容错）
                if (node.tagName === 'DIV' && node !== welcome && node.textContent.trim() !== '') {
                    hasMsg = true; break;
                }
            }
            if (hasMsg) welcome.classList.add('ac-welcome-mini');
            else welcome.classList.remove('ac-welcome-mini');
        }

        // 首次检查（深链回显场景）
        check();
        // 后续监听 col 子节点变化
        var mo = new MutationObserver(function () { check(); });
        mo.observe(col, { childList: true, subtree: false });
    }

    /* ---------- 2. 会话列表协作会话降噪 ---------- */
    function patchSessionList() {
        var list = document.getElementById('agentSessionList');
        if (!list) return;

        var SYS_PATTERNS = [
            /^来自下级[「『"]/,          // 来自下级「X」汇报 …
            /^\[巡检/,                  // [巡检 …]
            /巡检回执/,
            /巡检汇报/,
            /^\s*实例\s*#\d+\s*$/,      // 单独的 "实例 #1234"
        ];

        function classifyOne(row) {
            if (!row || !row.querySelector) return;
            var titleNode = row.querySelector('.ac-session-title');
            if (!titleNode) return;
            var text = (titleNode.textContent || '').trim();
            if (!text) return;
            var isSys = false;
            for (var i = 0; i < SYS_PATTERNS.length; i++) {
                if (SYS_PATTERNS[i].test(text)) { isSys = true; break; }
            }
            var container = row.closest('.ac-session') || row;
            if (isSys) container.classList.add('ac-session-collab');
            else container.classList.remove('ac-session-collab');
        }

        function scan() {
            var rows = list.querySelectorAll('.ac-session');
            for (var i = 0; i < rows.length; i++) classifyOne(rows[i]);
        }

        scan();
        var mo = new MutationObserver(function () { scan(); });
        mo.observe(list, { childList: true, subtree: true, characterData: true });
    }

    /* ---------- 3. 任务面板巡检降噪 ---------- */
    function patchTasksPanel() {
        var list = document.getElementById('agentTasksList');
        if (!list) return;

        function scan() {
            var rows = list.querySelectorAll('.ac-task');
            for (var i = 0; i < rows.length; i++) {
                var row = rows[i];
                var txt = (row.textContent || '');
                if (txt.indexOf('[巡检') === 0 || txt.indexOf('巡检回执') >= 0 || txt.indexOf('巡检汇报') >= 0) {
                    row.classList.add('ac-task-patrol');
                } else {
                    row.classList.remove('ac-task-patrol');
                }
            }
        }

        scan();
        var mo = new MutationObserver(function () { scan(); });
        mo.observe(list, { childList: true, subtree: true });
    }

    /* ---------- 4. 模式档位 chip 中文 tooltip ---------- */
    function patchTierTips() {
        var map = {
            ask:  '提问档：仅答问，不写文件、不执行命令。最便宜最快。',
            plan: '计划档：先列执行计划再实施。适合复杂任务前对齐方案。',
            code: '编码档：直接读/写/执行。最强但也最贵，文件会被真实修改。',
        };
        Object.keys(map).forEach(function (tier) {
            var btn = document.querySelector('.ac-tier-group .ac-tier-chip[data-tier="' + tier + '"]');
            if (btn && !btn.getAttribute('title')) btn.setAttribute('title', map[tier]);
        });

        // 沙盒 / 目标 chip 强化已有 tooltip（保留原 title 不动，仅补全）
        var sandbox = document.getElementById('agentSandboxChip');
        if (sandbox && !sandbox.getAttribute('data-pm-tip')) {
            var orig = sandbox.getAttribute('title') || '';
            sandbox.setAttribute('title', (orig ? orig + ' — ' : '') + '关闭后智能体可读写工作目录外文件，请谨慎。');
            sandbox.setAttribute('data-pm-tip', '1');
        }
        var goal = document.getElementById('agentGoalChip');
        if (goal && !goal.getAttribute('data-pm-tip')) {
            var orig2 = goal.getAttribute('title') || '';
            goal.setAttribute('title', (orig2 ? orig2 + ' — ' : '') + '开启后智能体会自动多轮推进直到目标达成，token 消耗显著增加。');
            goal.setAttribute('data-pm-tip', '1');
        }
    }

    /* ---------- 5. 会话 sid badge title ---------- */
    function patchSessionBadge() {
        var badge = document.getElementById('agentSessionBadge');
        if (!badge) return;
        if (!badge.getAttribute('title')) {
            badge.setAttribute('title', '当前会话 ID（点击复制）');
        }
    }

    /* ---------- boot ---------- */
    function boot() {
        safe(patchWelcome);
        safe(patchSessionList);
        safe(patchTasksPanel);
        safe(patchTierTips);
        safe(patchSessionBadge);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }

    // 模式档位 chip 渲染可能晚于 DOMContentLoaded（tree picker 懒加载），
    // 第二次兜底执行一次：
    setTimeout(function () {
        safe(patchTierTips);
        safe(patchSessionBadge);
    }, 1500);
})();
