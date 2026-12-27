/**
 * Request lifecycle trace explicit switch contract (Provider 面板模式：开壳不自动武装 Trace，防止污染测速)。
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

function assertChapter1PanelGate() {
  const runtime = read('app/code/Weline/Framework/Runtime/RequestLifecycleTrace.php');
  const boot = read('app/code/Weline/DeveloperWorkspace/view/statics/panel-shell/boot.js');
  const panelCore = read('app/code/Weline/DeveloperWorkspace/extends/module/Weline_Framework/Query/PanelCoreQueryProvider.php');
  return {
    ok: runtime.includes('isPanelTraceArmed')
      && runtime.includes('w_weline_trace_panel')
      && !runtime.includes('DEFAULT_PANEL_LEASE_TTL')
      && !runtime.includes('request_trace_lease_ttl')
      && !boot.includes('TRACE_LEASE_HEARTBEAT')
      && boot.includes('setTraceRecording')
      && boot.includes('panelTraceToggle')
      && panelCore.includes('panelTraceToggle'),
    hasPanelGate: runtime.includes('isPanelTraceArmed'),
    hasCookie: runtime.includes('w_weline_trace_panel'),
    noTtl: !runtime.includes('DEFAULT_PANEL_LEASE_TTL'),
    switchWired: boot.includes('panelTraceToggle') && panelCore.includes('panelTraceToggle'),
  };
}

function assertChapter2ExplicitToggleNoAutoArm() {
  const traceApi = read('app/code/Weline/DeveloperWorkspace/Api/Rest/V1/Trace.php');
  const panel = read('app/code/Weline/DeveloperWorkspace/view/hooks/dev-tool-panel.phtml');
  const panelCore = read('app/code/Weline/DeveloperWorkspace/extends/module/Weline_Framework/Query/PanelCoreQueryProvider.php');
  const observer = read('app/code/Weline/DeveloperWorkspace/Observer/DevToolPanelObserver.php');
  return {
    ok: traceApi.includes('function postPanel')
      && traceApi.includes('issuePanelTraceCookie')
      // 刻意禁止开面板/展开面板自动武装 Trace（防污染页面性能测试）
      && !panel.includes('setTraceRecording(true)')
      && panelCore.includes("'panelTraceToggle'")
      && panelCore.includes("'postPanel'")
      // 普通访客未武装不写 trace 存储
      && observer.includes('shouldStoreTracePayload')
      && !observer.includes('if (!Runtime::isPersistent())'),
    hasPostPanel: traceApi.includes('function postPanel'),
    noAutoOpenArm: !panel.includes('setTraceRecording(true)'),
    explicitOpRegistered: panelCore.includes("'panelTraceToggle'"),
  };
}

function assertChapter3TplPerfOverlay() {
  const runtime = read('app/code/Weline/Framework/Runtime/RequestLifecycleTrace.php');
  const traceApi = read('app/code/Weline/DeveloperWorkspace/Api/Rest/V1/Trace.php');
  const boot = read('app/code/Weline/DeveloperWorkspace/view/statics/panel-shell/boot.js');
  const panel = read('app/code/Weline/DeveloperWorkspace/view/hooks/dev-tool-panel.phtml');
  const panelCore = read('app/code/Weline/DeveloperWorkspace/extends/module/Weline_Framework/Query/PanelCoreQueryProvider.php');
  const unit = read('app/code/Weline/Framework/Test/Unit/Runtime/RequestLifecycleTraceTest.php');
  return {
    ok: runtime.includes('w_weline_tpl_perf')
      && runtime.includes('isPanelTplPerfArmed')
      && runtime.includes('issuePanelTplPerfCookie')
      && traceApi.includes('function postTplPerf')
      && panelCore.includes("'panelTplPerfToggle'")
      && boot.includes('setTplPerfOverlay')
      && boot.includes('panelTplPerfToggle')
      && panel.includes('toggle-tpl-perf')
      && panel.includes('模板耗时徽标')
      && unit.includes('testPanelTplPerfCookieArmsTemplateOverlayWithoutQuery'),
    cookie: runtime.includes('w_weline_tpl_perf'),
    api: traceApi.includes('function postTplPerf'),
    switchWired: boot.includes('setTplPerfOverlay') && panelCore.includes('panelTplPerfToggle'),
    ui: panel.includes('toggle-tpl-perf'),
  };
}

moduleDescribe(test, MODULE, '请求链路显式追踪开关（Provider 面板）', () => {
  test.setTimeout(60000);

  moduleCase(
    test,
    { module: MODULE, id: 'DW-TRACE-PANEL-CH1' },
    '通路：只认面板追踪门禁无TTL、开关经panel_core显式op',
    async () => {
      const result = assertChapter1PanelGate();
      expect(result.ok, JSON.stringify(result)).toBe(true);
    },
  );

  moduleCase(
    test,
    { module: MODULE, id: 'DW-TRACE-PANEL-CH2' },
    '通路：开壳不自动武装Trace，由显式开关切换',
    async () => {
      const result = assertChapter2ExplicitToggleNoAutoArm();
      expect(result.ok, JSON.stringify(result)).toBe(true);
    },
  );

  moduleCase(
    test,
    { module: MODULE, id: 'DW-TRACE-PANEL-CH3' },
    '通路：模板耗时徽标开关经 panel_core 显式操作武装',
    async () => {
      const result = assertChapter3TplPerfOverlay();
      expect(result.ok, JSON.stringify(result)).toBe(true);
    },
  );
});
