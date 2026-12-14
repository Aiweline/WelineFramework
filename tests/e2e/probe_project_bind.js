const { chromium } = require('playwright');
const BASE = 'https://p05113ef3.test.weline.com';
const FID = 41; // E2E实测-mwud94q4（副本）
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

  await page.goto(BASE + '/agent/frontend/flow', { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForTimeout(4000);

  // 0. 前置：把 flow 41 解绑（project_id=0），保证本次是真绑定
  const unbound = await page.evaluate(async (fid) => {
    const g = await (await fetch('/agent/api/v1/flow/flow?id=' + fid)).json();
    const f = g.data.flow;
    const r = await fetch('/agent/api/v1/flow/save', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        flow_id: fid, project_id: 0, name: f.name, description: f.description || '',
        status: f.status, graph: f.graph,
      }),
    });
    return (await r.json()).success;
  }, FID);
  check('前置解绑 flow ' + FID, unbound === true);
  await page.reload({ waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(4000);

  // 1. 项目下拉存在且已填充
  check('项目下拉控件存在', await page.locator('#flowProject').count() === 1);
  const opts = await page.locator('#flowProject option').allTextContents();
  check('项目下拉已填充', opts.length >= 2, 'opts=' + JSON.stringify(opts));

  // 2. API 确认当前未绑定
  const pre = await page.evaluate(async (fid) => {
    const j = await (await fetch('/agent/api/v1/flow/flow?id=' + fid)).json();
    return j.data.flow.project_id;
  }, FID);
  check('前置状态 project_id=0', parseInt(pre, 10) === 0, 'pid=' + pre);

  // 3. 按唯一名称打开 flow 41
  await page.locator('.af-flow-item', { hasText: 'E2E实测-mwud94q4（副本）' }).first().click();
  await page.waitForTimeout(2000);
  check('画布节点渲染', await page.locator('.af-nodebox').count() > 0,
    'nodes=' + await page.locator('.af-nodebox').count());
  // 下拉应回显「未绑定项目」
  const selVal = await page.locator('#flowProject').inputValue();
  check('打开后下拉=未绑定', selVal === '0', 'val=' + selVal);

  // 4. 选中验收项目并保存
  await page.locator('#flowProject').selectOption('1');
  await page.waitForTimeout(300);
  const saveRespP = page.waitForResponse(r => r.url().includes('/flow/save'), { timeout: 15000 }).catch(() => null);
  await page.locator('#flowSaveBtn').click();
  const saveResp = await saveRespP;
  check('保存请求发出', !!saveResp, saveResp ? saveResp.status() : 'no response');
  await page.waitForTimeout(800);

  // 5. API 复核 project_id=1
  const post = await page.evaluate(async (fid) => {
    const j = await (await fetch('/agent/api/v1/flow/flow?id=' + fid)).json();
    return j.data.flow.project_id;
  }, FID);
  check('project_id 已落库=1', parseInt(post, 10) === 1, 'pid=' + post);

  // 6. 派单抽屉全链路
  const card = page.locator('.af-nodebox').first();
  await card.locator('.af-node-head, .af-node-title, h3').first().click().catch(() => card.click());
  await page.waitForTimeout(800);
  await page.locator('button', { hasText: '派单' }).first().click();
  await page.waitForTimeout(800);
  const drawerMode = await page.locator('.af-chat-mode').getAttribute('data-m').catch(() => null);
  check('抽屉进入派单模式', drawerMode === 'dispatch', 'mode=' + drawerMode);
  const ta = page.locator('#afChatInput, .af-chat-input-row textarea').last();
  await ta.fill('只回复收到');
  const taskRespP = page.waitForResponse(r => r.url().includes('/flow/node-task'), { timeout: 20000 }).catch(() => null);
  await ta.press('Enter');
  const taskResp = await taskRespP;
  check('node-task 请求发出', !!taskResp, taskResp ? taskResp.status() : 'no response');
  if (taskResp) {
    const tj = await taskResp.json().catch(() => null);
    check('派单成功', tj && tj.success === true, 'msg=' + (tj && tj.msg));
  }
  await page.waitForTimeout(1500);
  const drawerText = await page.locator('.af-chat-msgs').last().textContent().catch(() => '');
  check('抽屉回执含任务下达', /任务已下达/.test(drawerText || ''), (drawerText || '').slice(-100));

  check('零 JS 错误', errors.length === 0, errors.slice(0, 3).join(' ; '));
  await browser.close();
  const fails = results.filter(r => !r.ok);
  console.log('\n==== ' + (results.length - fails.length) + '/' + results.length + ' PASS ====');
  fails.forEach(f => console.log('FAIL: ' + f.name + ' | ' + f.detail));
})().catch(e => { console.error('FATAL', e); process.exit(1); });
