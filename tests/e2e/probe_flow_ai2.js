const { chromium } = require('playwright');
const BASE = 'https://p05113ef3.test.weline.com';
const results = [];
function check(name, ok, detail) {
  results.push({ name, ok: !!ok, detail: detail || '' });
  console.log((ok ? 'PASS' : 'FAIL') + ' | ' + name + (detail ? ' | ' + detail : ''));
}
async function waitStreamDone(page, timeoutMs) {
  // 发送按钮重新可用 = 回合结束（finish() 里取消 disabled）
  const t0 = Date.now();
  while (Date.now() - t0 < timeoutMs) {
    const disabled = await page.locator('#afChatSend').isDisabled().catch(() => false);
    if (!disabled) return true;
    await page.waitForTimeout(1000);
  }
  return false;
}
async function sendAndWait(page, text, timeoutMs) {
  const ta = page.locator('#afChatInput');
  await ta.fill(text);
  await ta.press('Enter');
  return waitStreamDone(page, timeoutMs);
}
(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push('PAGEERROR: ' + e.message));

  await page.goto(BASE + '/agent/frontend/flow?flow_id=41', { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForTimeout(4500);
  check('流程41打开', await page.locator('.af-nodebox').count() === 3,
    'nodes=' + await page.locator('.af-nodebox').count());

  // 展开第一个节点卡
  const card = page.locator('.af-nodebox').first();
  await card.locator('.af-node-head, .af-node-title, h3').first().click().catch(() => card.click());
  await page.waitForTimeout(800);
  const ptaBefore = await card.locator('.af-field textarea').first().inputValue().catch(() => '');

  // ===== 1. 优化提示词 → 回填 =====
  await page.locator('.af-ai-opt').first().click();
  await page.waitForTimeout(800);
  check('优化抽屉模式', (await page.locator('.af-chat-mode').getAttribute('data-m')) === 'optimize');
  const optRespP = page.waitForResponse(r => r.url().includes('/flow/node-optimize'), { timeout: 60000 }).catch(() => null);
  await sendAndWait(page, '要求：更简洁，保留核心指令', 90000);
  const optResp = await optRespP;
  check('node-optimize 响应', !!optResp && optResp.status() === 200, optResp ? String(optResp.status()) : 'none');
  await page.waitForTimeout(1000);
  const drawerText1 = await page.locator('.af-chat-msgs').last().textContent().catch(() => '');
  check('优化结果入抽屉', /已回填|优化/.test(drawerText1 || '') || (drawerText1 || '').length > 30,
    (drawerText1 || '').slice(-80));
  const ptaAfter = await card.locator('.af-field textarea').first().inputValue().catch(() => '');
  check('节点提示词已回填', ptaAfter !== ptaBefore && ptaAfter.length > 10,
    'before=' + ptaBefore.length + 'B after=' + ptaAfter.length + 'B');

  // ===== 2. 节点助手（assist）→ 流式 =====
  await page.locator('.af-ai-assist').first().click();
  await page.waitForTimeout(2500); // canvas-session 创建
  const mode2 = await page.locator('.af-chat-mode').getAttribute('data-m').catch(() => null);
  check('节点助手模式', mode2 === 'assist', 'mode=' + mode2);
  const sessResp = page.waitForResponse(r => r.url().includes('/flow/canvas-session'), { timeout: 30000 }).catch(() => null);
  // 会话可能已在点击时创建；检查是否有 session
  const hasSession = await page.evaluate(() => !!(window.__flowApp && window.__flowApp.chat && window.__flowApp.chat.sessionId));
  check('画布会话已建', hasSession || !!(await sessResp), 'session=' + hasSession);
  const tAssist = Date.now();
  await sendAndWait(page, '只回复「收到」，不要修改任何节点', 150000);
  check('节点助手回合完成', Date.now() - tAssist < 150000);
  await page.waitForTimeout(800);
  const procCount = await page.locator('.af-proc-line').count();
  const msgs = await page.locator('.af-chat-msg.assistant').allTextContents();
  check('节点助手流式回复', msgs.length > 0 && msgs[msgs.length - 1].trim().length > 0,
    'assistantMsgs=' + msgs.length + ' last=' + (msgs[msgs.length - 1] || '').slice(0, 60));
  check('过程行渲染', procCount > 0, 'procLines=' + procCount);

  // ===== 3. 角色对话（task）→ 流式 =====
  await page.locator('.af-node-ai button', { hasText: '角色对话' }).first().click();
  await page.waitForTimeout(2500);
  const mode3 = await page.locator('.af-chat-mode').getAttribute('data-m').catch(() => null);
  check('角色对话模式', mode3 === 'task', 'mode=' + mode3);
  const tTask = Date.now();
  await sendAndWait(page, '你好，请只回复「收到」', 150000);
  check('角色对话回合完成', Date.now() - tTask < 150000);
  await page.waitForTimeout(800);
  const msgs2 = await page.locator('.af-chat-msg.assistant').allTextContents();
  check('角色对话流式回复', msgs2.length > 0 && msgs2[msgs2.length - 1].trim().length > 0,
    'last=' + (msgs2[msgs2.length - 1] || '').slice(0, 60));

  check('零 JS 错误', errors.length === 0, errors.slice(0, 3).join(' ; '));
  await browser.close();
  const fails = results.filter(r => !r.ok);
  console.log('\n==== ' + (results.length - fails.length) + '/' + results.length + ' PASS ====');
  fails.forEach(f => console.log('FAIL: ' + f.name + ' | ' + f.detail));
})().catch(e => { console.error('FATAL', e); process.exit(1); });
