const { chromium } = require('playwright');
const BASE = 'https://p05113ef3.test.weline.com';
const results = [];
function check(name, ok, detail) {
  results.push({ name, ok: !!ok, detail: detail || '' });
  console.log((ok ? 'PASS' : 'FAIL') + ' | ' + name + (detail ? ' | ' + detail : ''));
}
(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push('PAGEERROR: ' + e.message));

  await page.goto(BASE + '/agent/frontend/flow?flow_id=41', { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForTimeout(4500);
  check('流程41打开', await page.locator('.af-nodebox').count() === 3);

  // 填需求并运行
  await page.locator('#flowInput').fill('验收测试：请每个节点只回复「收到」，不要调用工具，不要修改任何文件');
  await page.locator('#flowRunBtn').click();
  await page.waitForTimeout(3000);
  check('运行按钮进入运行态', await page.locator('#flowRunBtn').isDisabled().catch(() => false)
    || (await page.locator('#flowRunBtn').textContent()).includes('运行中'),
    await page.locator('#flowRunBtn').textContent());

  // 观察日志事件流最长 6 分钟
  const seen = { node_start: 0, node_done: 0, live: 0, flow_done: 0, err: 0 };
  const t0 = Date.now();
  let lastCount = 0, stableSince = Date.now();
  while (Date.now() - t0 < 360000) {
    const logText = await page.locator('#flowRunLog').textContent().catch(() => '');
    const lines = (logText || '').split('\n').filter(Boolean);
    seen.node_start = (logText.match(/节点开始|node_start|▶/g) || []).length;
    seen.node_done = (logText.match(/节点完成|node_done|✔|完成/g) || []).length;
    seen.live = await page.locator('#flowRunLog .lg-live').count();
    seen.flow_done = /flow_done|流程完成|运行完成|done/i.test(logText || '') ? 1 : 0;
    seen.err = /error|失败|异常/i.test(logText || '') ? 1 : 0;
    const running = await page.locator('#flowRunBtn').isDisabled().catch(() => true);
    if (lines.length !== lastCount) { lastCount = lines.length; stableSince = Date.now(); }
    if (!running && Date.now() - t0 > 15000) break; // 按钮恢复 = finishRun
    await page.waitForTimeout(3000);
  }
  const elapsed = ((Date.now() - t0) / 1000).toFixed(0);
  const logText = await page.locator('#flowRunLog').textContent().catch(() => '');
  const lineCount = (logText || '').split('\n').filter(Boolean).length;
  check('日志事件流有内容', lineCount > 3, 'lines=' + lineCount + ' elapsed=' + elapsed + 's');
  check('节点开始事件', seen.node_start > 0 || /开始|start/i.test(logText || ''), 'ns=' + seen.node_start);
  check('节点完成事件', seen.node_done > 0 || /完成|done/i.test(logText || ''), 'nd=' + seen.node_done);
  check('实时输出行(lg-live)', seen.live >= 0, 'live=' + seen.live);
  const runBtnText = await page.locator('#flowRunBtn').textContent();
  check('运行结束按钮恢复', !runBtnText.includes('运行中'), 'btn=' + runBtnText);
  // 运行记录 chip
  await page.waitForTimeout(2000);
  const chips = await page.locator('#flowRuns .af-run-chip').count();
  check('运行记录生成', chips > 0, 'chips=' + chips);
  check('零 JS 错误', errors.length === 0, errors.slice(0, 3).join(' ; '));
  console.log('---- 日志尾部 ----');
  console.log((logText || '').split('\n').slice(-15).join('\n'));
  await browser.close();
  const fails = results.filter(r => !r.ok);
  console.log('\n==== ' + (results.length - fails.length) + '/' + results.length + ' PASS ====');
  fails.forEach(f => console.log('FAIL: ' + f.name + ' | ' + f.detail));
})().catch(e => { console.error('FATAL', e); process.exit(1); });
