const { chromium } = require('playwright');
const results = [];
function check(name, ok, detail) { results.push({name,ok:!!ok}); console.log((ok?'PASS':'FAIL')+' | '+name+(detail?' | '+detail:'')); }
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext()).newPage();
  const errs = [];
  page.on('pageerror', e => errs.push(e.message));
  await page.goto('https://p05113ef3.test.weline.com/agent/frontend/chat', { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp')||{}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(2000);

  // 用普通聊天会话 1989（非流程节点会话，回合能跑长）
  const target = 1989, other = 1889;
  const dotOf = () => page.evaluate((sid) => {
    const n = document.querySelector('.ac-session[data-session-id="' + sid + '"] .ac-session-dot');
    return n ? { cls: n.className, tip: n.title } : 'NO_ITEM';
  }, target);

  await page.evaluate((sid) => document.getElementById('agentChatApp').__agentChatApp.openSession(sid), target);
  await page.waitForTimeout(2500);
  const before = await dotOf();

  await page.locator('#agentInput').fill('请详细写一篇约400字的产品使用指南，分四个步骤，每步一句话。');
  await page.locator('#agentSend').click();
  // 回合进行中切到另一会话（后台回合场景），分两次刷新抓 running 窗口
  await page.waitForTimeout(3000);
  await page.evaluate((sid) => document.getElementById('agentChatApp').__agentChatApp.openSession(sid), other);
  await page.waitForTimeout(800);
  await page.evaluate(() => document.getElementById('agentChatApp').__agentChatApp.refreshSessionDots());
  await page.waitForTimeout(1500);
  const during1 = await dotOf();
  await page.waitForTimeout(3000);
  await page.evaluate(() => document.getElementById('agentChatApp').__agentChatApp.refreshSessionDots());
  await page.waitForTimeout(1500);
  const during2 = await dotOf();
  const sawRunning = [during1, during2].some(d => typeof d === 'object' && /\brunning\b/.test(d.cls));
  check('后台回合出现 running 色点', sawRunning, JSON.stringify({before, during1, during2}));

  // 等回合结束 → 再刷新，色点应脱离 running
  const t0 = Date.now();
  while (Date.now() - t0 < 120000) {
    const busy = await page.evaluate(() => document.getElementById('agentChatApp').__agentChatApp.sending);
    if (!busy && Date.now() - t0 > 3000) break;
    await page.waitForTimeout(2000);
  }
  await page.evaluate(() => document.getElementById('agentChatApp').__agentChatApp.refreshSessionDots());
  await page.waitForTimeout(1500);
  const after = await dotOf();
  check('回合结束色点脱离 running', typeof after === 'object' && !/\brunning\b/.test(after.cls), JSON.stringify(after));
  check('零JS错误', errs.length === 0, errs.slice(0,2).join(';'));
  console.log('--- ' + results.filter(x=>x.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(x=>x.ok)?0:1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
