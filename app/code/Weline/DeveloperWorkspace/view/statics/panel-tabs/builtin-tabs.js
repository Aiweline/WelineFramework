/**
 * 内建三件套（耗时统计 / 框架 / 文档）的 Provider Tab bundle。
 * 三个 Tab 各自有 PanelTabProvider manifest，共用本 bundle（壳保证脚本只加载执行一次）。
 */
(function (window, document) {
    'use strict';

    function register(tabId, paneId) {
        window.WelinePanelRegistry.define(tabId, {
            mount: function (root, ctx) {
                var builtin = window.DevToolPanel;
                if (builtin && typeof builtin.showBuiltin === 'function') {
                    builtin.showBuiltin(paneId);
                    return Promise.resolve();
                }
                return Promise.reject(new Error('DevToolPanel builtin core is unavailable'));
            },
            unmount: function () {},
            report: function (ctx) {
                return {
                    tab: ctx.id,
                    contractVersion: 'weline-panel-builtin/v1'
                };
            }
        });
    }

    if (typeof window.WelinePanelRegistry !== 'undefined' && window.WelinePanelRegistry) {
        register('performance', 'performance');
        register('framework', 'framework');
        register('docs', 'docs');
    }
})(window, document);
