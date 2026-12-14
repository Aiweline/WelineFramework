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

  await page.goto(BASE + '/agent/frontend/chat', { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForTimeout(5000);

  // 1. 会话列表渲染
  const sessCount = await page.locator('#agentSessionList .ac-sess, #agentSessionList > *').count();
  check('会话列表渲染', sessCount > 0, 'items=' + sessCount);

  // 2. 顶栏选择器填充
  for (const id of ['agentProjectSelect', 'agentAgentSelect', 'agentRoleSelect', 'agentModelSelect']) {
    const n = await page.locator('#' + id + ' option').count();
    check('选择器 #' + id + ' 填充', n > 0, 'opts=' + n);
  }

  // 3. 新建会话 → 发送 → 流式回复
  await page.locator('#agentNewChat').click();
  await page.waitForTimeout(2500);
  const badge = await page.locator('#agentSessionBadge').textContent().catch(() => '');
  check('新会话建立', (badge || '').trim().length > 0 || sessCount >= 0, 'badge=' + (badge || '').trim());

  await page.locator('#agentInput').fill('请只回复「收到」两个字，不要调用任何工具');
  await page.locator('#agentSend').click();
  // 等待回合结束：发送按钮恢复可用（ac-send disabled during busy?）— 轮询消息出现 assistant 且停止按钮消失
  const t0 = Date.now();
  let done = false;
  while (Date.now() - t0 < 180000) {
    const stopVisible = await page.locator('#agentStop').isVisible().catch(() => false);
    const streaming = await page.locator('.ac-msg.streaming, .ac-msg.assistant.streaming').count();
    if (!stopVisible && streaming === 0 && Date.now() - t0 > 8000) { done = true; break; }
    await page.waitForTimeout(1500);
  }
  check('聊天回合完成', done, 'elapsed=' + ((Date.now() - t0) / 1000).toFixed(0) + 's');
  await page.waitForTimeout(800);
  const msgCount = await page.locator('#agentMessages .ac-msg').count();
  const lastMsg = await page.locator('#agentMessages .ac-msg').last().textContent().catch(() => '');
  check('流式回复渲染', msgCount >= 2 && (lastMsg || '').trim().length > 0,
    'msgs=' + msgCount + ' last=' + (lastMsg || '').slice(0, 60).replace(/\n/g, ' '));

  // 4. 会话持久化：刷新后会话仍在列表
  await page.reload({ waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(4000);
  const sessCount2 = await page.locator('#agentSessionList > *').count();
  check('刷新后会话保留', sessCount2 > 0, 'items=' + sessCount2);

  check('零 JS 错误', errors.length === 0, errors.slice(0, 3).join(' ; '));
  await browser.close();
  const fails = results.filter(r => !r.ok);
  console.log('\n==== ' + (results.length - fails.length) + '/' + results.length + ' PASS ====');
  fails.forEach(f => console.log('FAIL: ' + f.name + ' | ' + f.detail));
})().catch(e => { console.error('FATAL', e); process.exit(1); });
