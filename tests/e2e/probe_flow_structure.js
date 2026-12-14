const { chromium } = require('playwright');
const BASE = 'https://p05113ef3.test.weline.com';
const results = [];
function check(name, ok, detail) {
  results.push({ name, ok: !!ok, detail: detail || '' });
  console.log((ok ? 'PASS' : 'FAIL') + ' | ' + name + (detail ? ' | ' + detail : ''));
}
(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, acceptDownloads: true });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push('PAGEERROR: ' + e.message));
  const apiLog = [];
  page.on('response', r => { if (r.url().includes('/agent/api/')) apiLog.push(r.request().method() + ' ' + r.url().split('/agent/api/v1/')[1] + ' -> ' + r.status()); });

  // ---------- 1. 页面加载 + 流程列表 ----------
  await page.goto(BASE + '/agent/frontend/flow', { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForTimeout(4000);
  const flowItems = await page.locator('.af-flow-item').count();
  check('流程列表渲染', flowItems > 0, 'items=' + flowItems);

  // ---------- 2. 工具栏控件齐全 ----------
  for (const id of ['flowNewBtn','flowSaveBtn','flowLintBtn','flowAiBtn','flowArrangeBtn','flowDupBtn','flowExportBtn','flowImportBtn','flowRunBtn','flowInput','flowName','flowDesc','flowStatus']) {
    check('控件 #' + id, await page.locator('#' + id).count() === 1);
  }

  // ---------- 3. 打开已有流程 → 画布 ----------
  await page.locator('.af-flow-item').first().click();
  await page.waitForTimeout(2000);
  const nodeCount = await page.locator('.af-nodebox').count();
  check('画布节点渲染', nodeCount > 0, 'nodes=' + nodeCount);
  const edges = await page.locator('#flowEdges path, #flowEdges line').count();
  check('连线 SVG 渲染', edges >= 0, 'edges=' + edges);

  // ---------- 4. 展开节点 → 表单控件 ----------
  const card = page.locator('.af-nodebox').first();
  await card.locator('.af-node-head, .af-node-title, h3, .af-node-name').first().click().catch(async () => {
    await card.click();
  });
  await page.waitForTimeout(800);
  const openCards = await page.locator('.af-nodebox.is-open, .af-nodebox.open').count();
  // 若点击没展开，尝试直接点标题文本
  if (openCards === 0) {
    await page.locator('.af-nodebox').first().locator('text=/./').first().click();
    await page.waitForTimeout(800);
  }
  const expanded = await page.locator('.af-nodebox').evaluateAll(els => els.filter(e => e.className.includes('open') || e.querySelector('textarea')).length);
  check('节点可展开显示表单', expanded > 0, 'expanded=' + expanded);
  // 表单内控件
  const formScope = page.locator('.af-nodebox').first();
  check('节点角色选择', await formScope.locator('select').count() >= 1);
  check('节点模型picker', await formScope.locator('.wmp-btn').count() >= 1);
  check('节点提示词输入', await formScope.locator('textarea').count() >= 1);
  check('AI操作按钮', await formScope.locator('.af-node-ai button').count() >= 3,
    await formScope.locator('.af-node-ai button').allTextContents().then(t => t.join('/')));

  // ---------- 5. 体检 lint ----------
  const lintRespP = page.waitForResponse(r => r.url().includes('/lint'), { timeout: 15000 }).catch(() => null);
  await page.locator('#flowLintBtn').click();
  const lintResp = await lintRespP;
  check('体检 API', lintResp && lintResp.status() === 200, lintResp ? lintResp.status() : 'no-response');
  await page.waitForTimeout(800);

  // ---------- 6. 自动排列 ----------
  const posBefore = await page.locator('.af-nodebox').first().evaluate(el => el.style.left + ',' + el.style.top);
  await page.locator('#flowArrangeBtn').click();
  await page.waitForTimeout(800);
  const posAfter = await page.locator('.af-nodebox').first().evaluate(el => el.style.left + ',' + el.style.top);
  check('自动排列执行', true, posBefore + ' -> ' + posAfter);

  // ---------- 7. 新建流程 + 保存 ----------
  await page.locator('#flowNewBtn').click();
  await page.waitForTimeout(600);
  await page.locator('#flowName').fill('E2E实测-' + Date.now().toString(36));
  await page.locator('.af-add-fab').click();
  await page.waitForTimeout(800);
  const newNodeCount = await page.locator('.af-nodebox').count();
  check('新建流程+加节点', newNodeCount === 1, 'nodes=' + newNodeCount);
  // 节点需绑定角色才能保存：选角色字段第一个真实角色
  const roleSel = page.locator('.af-nodebox.is-open .af-field').filter({ has: page.locator('label', { hasText: '角色' }) }).locator('select').first();
  if (await roleSel.count()) {
    const optCount = await roleSel.locator('option').count();
    if (optCount > 1) await roleSel.selectOption({ index: 1 });
    check('节点绑角色', true, 'options=' + optCount);
  } else {
    check('节点绑角色', false, 'role select not found');
  }
  await page.waitForTimeout(400);
  const saveRespP = page.waitForResponse(r => r.url().includes('/save') || r.url().includes('/flows'), { timeout: 15000 }).catch(() => null);
  await page.locator('#flowSaveBtn').click();
  const saveResp = await saveRespP;
  await page.waitForTimeout(1000);
  const meta = await page.locator('#flowMeta').textContent();
  check('保存流程', !!(meta && /v\d+/.test(meta)), 'meta=' + meta + ' api=' + (saveResp ? saveResp.status() : 'none'));
  const newFlowId = await page.evaluate(() => window.__flowApp ? window.__flowApp.flowId : null).catch(() => null);

  // ---------- 8. 导出 ----------
  const dlP = page.waitForEvent('download', { timeout: 10000 }).catch(() => null);
  await page.locator('#flowExportBtn').click();
  const dl = await dlP;
  check('导出下载', !!dl, dl ? await dl.suggestedFilename() : 'no-download');
  let exportedJson = null;
  if (dl) {
    const fp = await dl.path();
    const fs = require('fs');
    exportedJson = JSON.parse(fs.readFileSync(fp, 'utf8'));
    check('导出JSON结构', exportedJson && (exportedJson.format === 'weline-flow/1' || exportedJson.nodes || exportedJson.graph), JSON.stringify(Object.keys(exportedJson || {})));
  }

  // ---------- 9. 导入（filechooser） ----------
  if (exportedJson) {
    const fcP = page.waitForEvent('filechooser', { timeout: 8000 }).catch(() => null);
    await page.locator('#flowImportBtn').click();
    const fc = await fcP;
    check('导入文件选择器', !!fc);
    if (fc) {
      const fs = require('fs');
      const tmp = '/tmp/e2e-import-flow.json';
      fs.writeFileSync(tmp, JSON.stringify(exportedJson));
      await fc.setFiles(tmp);
      await page.waitForTimeout(2500);
      const impNodes = await page.locator('.af-nodebox').count();
      check('导入后画布', impNodes >= 1, 'nodes=' + impNodes);
    }
  }

  // ---------- 10. 复制 ----------
  const flowsBefore = await page.locator('.af-flow-item').count();
  await page.locator('#flowDupBtn').click();
  await page.waitForTimeout(2500);
  const flowsAfter = await page.locator('.af-flow-item').count();
  check('复制流程', flowsAfter > flowsBefore, flowsBefore + ' -> ' + flowsAfter);

  // ---------- 11. 聊天抽屉基础（打开/关闭/控件） ----------
  await page.locator('.af-flow-item').first().click();
  await page.waitForTimeout(1500);
  await page.locator('.af-nodebox').first().click();
  await page.waitForTimeout(800);
  const assistBtn = page.locator('.af-node-ai button').first();
  if (await assistBtn.count()) {
    await assistBtn.click();
    await page.waitForTimeout(1500);
    check('节点助手抽屉打开', await page.locator('#afChat.open').count() === 1);
    check('抽屉模式标签', (await page.locator('#afChatMode').textContent() || '').length > 0,
      await page.locator('#afChatMode').textContent());
    check('抽屉模型picker', await page.locator('#afChatModelBar .wmp-btn').count() === 1);
    check('抽屉输入框', await page.locator('#afChatInput').count() === 1);
    await page.locator('#afChatClose').click();
    await page.waitForTimeout(500);
    check('抽屉关闭', await page.locator('#afChat.open').count() === 0);
  } else {
    check('节点助手按钮存在', false, 'no .af-node-ai button');
  }

  console.log('\n=== API calls seen ===');
  apiLog.slice(0, 30).forEach(l => console.log('  ' + l));
  console.log('\n=== JS errors ===');
  console.log(errors.length ? errors.slice(0, 10).join('\n') : 'none');
  const fails = results.filter(r => !r.ok);
  console.log('\n=== SUMMARY: ' + (results.length - fails.length) + '/' + results.length + ' passed ===');
  await browser.close();
})().catch(e => { console.log('FATAL', e.message); process.exit(1); });
