/**
 * DeveloperWorkspace 核心 Web Vitals 采集规则包。
 * 所有指标为当前浏览器实测值（非节流模拟）。
 */
(function (window) {
    'use strict';

    function reg(id, fn) { window.WelinePanelAuditRegistry.defineRule(id, fn); }

    function level(value, goodMax, warnMax) {
        if (value <= goodMax) return 'pass';
        if (value <= warnMax) return 'warn';
        return 'fail';
    }

    reg('lcp-element', function (ctx) {
        var lcp = ctx.perf.lcp || null;
        if (!lcp || !lcp.time) {
            return { ruleId: 'lcp-element', status: 'na', summary: '当前浏览器未捕获到 LCP 记录（页面已在后台或浏览器不支持）。', metrics: [], items: [] };
        }
        var sec = lcp.time / 1000;
        var st = level(lcp.time, 2500, 4000);
        var items = [];
        var el = lcp.element || null;
        var target = el || lcp.selector || null;
        if (target && st !== 'pass') {
            items.push(ctx.helpers.buildItem('lcp-element', st === 'fail' ? 'critical' : 'warning',
                target,
                'LCP 实测 ' + lcp.time.toFixed(0) + 'ms' + (lcp.url ? '，资源: ' + lcp.url : ''),
                '优化 LCP 图片尺寸/预加载（fetchpriority=high）、减少阻塞资源；让主视觉图片走稳定的静态尺寸与合理压缩格式。'
            ));
        }
        return {
            ruleId: 'lcp-element',
            status: st,
            metrics: [{ label: 'LCP', value: Math.round(lcp.time) + ' ms', threshold: '≤2500ms', level: st === 'pass' ? 'pass' : 'fail' }],
            summary: 'LCP 实测 ' + (sec).toFixed(2) + ' s（本机未节流）',
            items: items
        };
    });

    reg('cls-sources', function (ctx) {
        var cls = ctx.perf.cls || { value: 0, sources: [] };
        var val = Number(cls.value || 0);
        var st = level(val, 0.1, 0.25);
        var items = (cls.sources || []).slice(0, 15).map(function (s) {
            if (st === 'pass') return null;
            return ctx.helpers.buildItem('cls-sources', st === 'fail' ? 'warning' : 'notice',
                s.element || s.selector || null,
                'CLS 会话窗口实测 ' + val.toFixed(3) + '（该元素发生位移）',
                '为图片、字体容器、异步广告/推荐位预留固定宽高或骨架占位（skeleton），避免加载完成后撑开布局。'
            );
        }).filter(function (x) { return !!x; });
        return {
            ruleId: 'cls-sources',
            status: st,
            metrics: [{ label: 'CLS', value: val.toFixed(3), threshold: '≤0.1', level: st === 'pass' ? 'pass' : (st === 'warn' ? 'warn' : 'fail') }],
            summary: 'CLS 实测 ' + val.toFixed(3) + '，捕获到 ' + (cls.sources || []).length + ' 个位移来源',
            items: items
        };
    });

    reg('ttfb-fcp-breakdown', function (ctx) {
        var n = ctx.perf.nav || {};
        var ttfb = Number(n.ttfb || 0), fcp = Number(n.fcp || 0);
        var stT = level(ttfb, 800, 1800), stF = level(fcp, 1800, 3000);
        var st = (stT === 'fail' || stF === 'fail') ? 'warn' : ((stT === 'warn' || stF === 'warn') ? 'warn' : 'pass');
        return {
            ruleId: 'ttfb-fcp-breakdown',
            status: st,
            metrics: [
                { label: 'TTFB', value: Math.round(ttfb) + ' ms', threshold: '≤800ms', level: stT === 'pass' ? 'pass' : (stT === 'warn' ? 'warn' : 'fail') },
                { label: 'FCP', value: fcp ? Math.round(fcp) + ' ms' : '—', threshold: '≤1800ms', level: stF === 'pass' ? 'pass' : (stF === 'warn' ? 'warn' : 'fail') },
                { label: 'DOM Interactive', value: Math.round(n.domInteractive || 0) + ' ms', threshold: '', level: 'info' },
                { label: 'Load', value: Math.round(n.loadEnd || 0) + ' ms', threshold: '', level: 'info' }
            ],
            summary: 'TTFB ' + Math.round(ttfb) + 'ms，FCP ' + (fcp ? Math.round(fcp) + 'ms' : '未捕获') + '（本机实测，未节流）',
            items: []
        };
    });

    reg('longtask-tbt-estimate', function (ctx) {
        var lt = ctx.perf.longtasks || { count: 0, tbt: 0 };
        var tbt = Number(lt.tbt || 0);
        var st = level(tbt, 200, 600);
        return {
            ruleId: 'longtask-tbt-estimate',
            status: st,
            metrics: [{ label: 'TBT(估算)', value: Math.round(tbt) + ' ms', threshold: '≤200ms（未节流估算）', level: st === 'pass' ? 'pass' : (st === 'warn' ? 'warn' : 'fail') }],
            summary: '检测到 ' + lt.count + ' 个长任务（>50ms），阻塞估算 ' + Math.round(tbt) + 'ms（未模拟 CPU 降速）',
            items: []
        };
    });
})(window);
