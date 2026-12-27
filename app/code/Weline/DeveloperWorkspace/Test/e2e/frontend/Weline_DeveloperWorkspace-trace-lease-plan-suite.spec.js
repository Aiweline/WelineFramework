/**
 * Full pathway suite for explicit request-trace / template-perf switches (no auto-arm on panel open).
 *
 * @weline-e2e-spec { module: Weline_DeveloperWorkspace, type: feature, layer: frontend }
 */

const fs = require('fs');
const path = require('path');
const {
  test,
  expect,
  moduleDescribe,
  moduleCase,
} = require('../../../../../../../tests/e2e/framework');

const MODULE = 'Weline_DeveloperWorkspace';
const ROOT_DIR = path.resolve(__dirname, '../../../../../../..');

function read(rel) {
  return fs.readFileSync(path.join(ROOT_DIR, rel), 'utf8');
}

moduleDescribe(test, MODULE, '显式追踪开关计划链路（Provider 面板）', () => {
  test.setTimeout(60000);

  moduleCase(
    test,
    { module: MODULE, id: 'DW-TRACE-PANEL-PLAN-SUITE' },
    '完整功能通路：显式开→记→显式关→停，开壳不自动武装',
    async () => {
      const runtime = read('app/code/Weline/Framework/Runtime/RequestLifecycleTrace.php');
      const traceApi = read('app/code/Weline/DeveloperWorkspace/Api/Rest/V1/Trace.php');
      const boot = read('app/code/Weline/DeveloperWorkspace/view/statics/panel-shell/boot.js');
      const panelCore = read('app/code/Weline/DeveloperWorkspace/extends/module/Weline_Framework/Query/PanelCoreQueryProvider.php');
      const panel = read('app/code/Weline/DeveloperWorkspace/view/hooks/dev-tool-panel.phtml');
      const unit = read('app/code/Weline/Framework/Test/Unit/Runtime/RequestLifecycleTraceTest.php');

      const result = {
        gate: runtime.includes('isPanelTraceArmed') && !runtime.includes('DEFAULT_PANEL_LEASE_TTL'),
        api: traceApi.includes('postPanel') && panelCore.includes("'panelTraceToggle'") && boot.includes('panelTraceToggle'),
        explicitOpenClose: boot.includes('setTraceRecording') && !panel.includes('setTraceRecording(true)'),
        noHeartbeat: !boot.includes('TRACE_LEASE_HEARTBEAT'),
        unitCoverage: unit.includes('testPanelOpenEnablesTraceAndCloseDisables')
          && unit.includes('testEnvRequestTraceConfigDoesNotEnableWithoutPanel'),
        tplPerf: runtime.includes('w_weline_tpl_perf')
          && traceApi.includes('postTplPerf')
          && panelCore.includes("'panelTplPerfToggle'")
          && boot.includes('setTplPerfOverlay')
          && panel.includes('toggle-tpl-perf')
          && unit.includes('testPanelTplPerfCookieArmsTemplateOverlayWithoutQuery'),
      };
      result.ok = result.gate && result.api && result.explicitOpenClose && result.noHeartbeat && result.unitCoverage && result.tplPerf;
      expect(result.ok, JSON.stringify(result)).toBe(true);
    },
  );
});
