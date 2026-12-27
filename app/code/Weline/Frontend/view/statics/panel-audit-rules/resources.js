/**
 * Frontend JS/CSS 阻塞与体积体检规则包。
 */
(function (window, document) {
    'use strict';

    function reg(id, fn) { window.WelinePanelAuditRegistry.defineRule(id, fn); }

    function resourceMap() {
        var map = {};
        (performance.getEntriesByType('resource') || []).forEach(function (e) {
            map[e.name.split('#')[0]] = e;
        });
        return map;
    }

    reg('render-blocking-script', function (ctx) {
        var items = [];
        Array.prototype.slice.call(document.querySelectorAll('script[src]')).forEach(function (s) {
            if (s.closest(ctx.excludeSelector)) return;
            var type = (s.getAttribute('type') || '').toLowerCase();
            if (type && type !== 'text/javascript' && type !== 'application/javascript') return; // module / importmap 等不阻塞方式
            var hasDefer = s.hasAttribute('defer') || s.hasAttribute('async') || s.defer || s.async;
            var inHead = s.parentElement && s.parentElement.tagName === 'HEAD';
            if (!hasDefer && inHead) {
                items.push(ctx.helpers.buildItem('render-blocking-script', 'critical', s,
                    'head 内外链 script 未加 defer/async，会阻塞 HTML 解析与首屏渲染：' + (s.src || '').split('?')[0],
                    '非首屏必需脚本加 defer；统计/营销第三方脚本改 async 或延后到交互后加载。'
                ));
            } else if (!hasDefer) {
                items.push(ctx.helpers.buildItem('render-blocking-script', 'warning', s,
                    'body 内同步外链 script（位于内容流中阻塞后续解析）：' + (s.src || '').split('?')[0],
                    '确认是否可改为 defer 或移到首屏内容之后加载，并检查是否属于 Weline 框架 runtime 基座（基座脚本按框架既定顺序保留）。'
                ));
            }
        });
        return { ruleId: 'render-blocking-script', status: items.length ? 'warn' : 'pass', summary: items.length ? items.length + ' 个同步外链脚本未 defer/async' : '未发现未 defer 的外链阻塞脚本', items: items, metrics: [] };
    });

    reg('render-blocking-stylesheet', function (ctx) {
        var map = resourceMap();
        var items = [];
        Array.prototype.slice.call(document.querySelectorAll('link[rel="stylesheet"]')).forEach(function (l) {
            if (l.closest(ctx.excludeSelector)) return;
            var media = (l.getAttribute('media') || 'all').toLowerCase().trim();
            var nonBlocking = media === 'print' || media.indexOf('(max-width: 0px)') !== -1 || l.getAttribute('disabled') !== null;
            var url = l.href || '';
            var entry = map[url];
            var sizeKb = entry && entry.decodedBodySize ? Math.round(entry.decodedBodySize / 1024) : 0;
            if (!nonBlocking) {
                items.push(ctx.helpers.buildItem('render-blocking-stylesheet', sizeKb > 120 ? 'warning' : 'notice', l,
                    '阻塞首屏渲染的样式表' + (sizeKb ? '（解码大小 ' + sizeKb + 'KB）' : '') + '：' + url.split('?')[0],
                    sizeKb > 120 ? '拆分未使用样式、精简组件库全量 CSS，非首屏样式改为 media 条件或异步加载；保留首屏关键骨架 CSS。' : '首屏关键 CSS 保持精简内联/合并，其余非关键样式延后加载。'
                ));
            }
        });
        return { ruleId: 'render-blocking-stylesheet', status: items.length ? 'info' : 'pass', summary: items.length ? items.length + ' 个首屏样式表（其中超大项已标警告）' : '未发现阻塞样式表', items: items, metrics: [] };
    });

    reg('large-javascript', function (ctx) {
        var items = [];
        var resources = performance.getEntriesByType('resource') || [];
        var totalTransfer = 0;
        resources.forEach(function (r) {
            if (r.initiatorType !== 'script' && !/\.js($|\?)/i.test(r.name)) return;
            totalTransfer += (r.transferSize || r.encodedBodySize || 0);
            var kb = Math.round((r.decodedBodySize || 0) / 1024);
            if (kb <= 260) return;
            var scriptEl = Array.prototype.slice.call(document.querySelectorAll('script[src]')).find(function (s) { return s.src === r.name; }) || null;
            items.push(ctx.helpers.buildItem('large-javascript', 'warning', scriptEl || null,
                'JS 解码体积 ' + kb + 'KB（阈值 260KB）' + (r.encodedBodySize ? '，传输 ' + Math.round(r.encodedBodySize / 1024) + 'KB' : '（跨域未配 TAO，体积字段不可读）') + '：' + r.name.split('?')[0],
                '拆包懒加载非首屏功能模块，检查是否把整包库（编辑器/图表/图标全集）打进了首屏全局 bundle。'
            ));
        });
        return { ruleId: 'large-javascript', status: items.length ? 'warn' : 'pass', summary: items.length ? items.length + ' 个 JS 资源超过 260KB' : '未发现超过 260KB 的大 JS 文件', items: items, metrics: [{ label: 'JS 总传输', value: Math.round(totalTransfer / 1024) + ' KB', threshold: '', level: 'info' }] };
    });
})(window, document);
