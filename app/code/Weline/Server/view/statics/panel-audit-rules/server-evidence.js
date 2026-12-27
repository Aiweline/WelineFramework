/**
 * Weline_Server 服务端口径与追踪上下文规则。
 */
(function (window) {
    'use strict';
    window.WelinePanelAuditRegistry.defineRule('server-fpc-context', function (ctx) {
        var se = ctx.serverEvidence || {};
        var pierced = ctx.fpcMode === 'pierce';
        var warnPierce = pierced && ctx.fpcExpectHit === true;
        return {
            ruleId: 'server-fpc-context',
            status: warnPierce ? 'warn' : 'pass',
            metrics: [
                { label: '测速页面口径', value: pierced ? 'URL 带穿章（FPC 穿透/MISS）' : 'URL 无穿章（可走访客 FPC HIT）', threshold: '测访客速度请选无穿章口径', level: warnPierce ? 'warn' : 'pass' },
                { label: '后端运行时', value: (se.runtime || 'unknown') + (se.isWls ? ' (WLS)' : '') + ' · PHP ' + (se.phpVersion || ''), threshold: '', level: 'info' },
                { label: 'Trace 追踪状态', value: se.traceArmed ? '已开启（会增加服务端计时开销）' : '未开启（访客基线干净）', threshold: '', level: se.traceArmed ? 'warn' : 'pass' },
                { label: '本请求 Trace', value: se.trace ? ('可用，span=' + se.trace.span_count) : '未采集（未武装或已过期）', threshold: '', level: 'info' }
            ],
            summary: pierced ? '当前测试 URL 带穿章，服务端处于穿透缓存状态（非真实访客 HIT 速度）' : '当前测试 URL 未带穿章，口径符合访客访问',
            items: []
        };
    });
})(window);
