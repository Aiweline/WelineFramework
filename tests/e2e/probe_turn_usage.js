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
  await page.waitForTimeout(1200);
  await page.evaluate(() => { document.getElementById('agentChatApp').__agentChatApp.openSession(1980); });
  await page.waitForTimeout(2500);
  const before = await page.evaluate(() => document.querySelectorAll('.ac-msg').length);
  await page.locator('#agentInput').fill('只回复「好」一个字');
  await page.locator('#agentSend').click();
  const t0 = Date.now();
  while (Date.now() - t0 < 120000) {
    const busy = await page.evaluate(() => document.getElementById('agentChatApp').__agentChatApp.sending);
    if (!busy && Date.now() - t0 > 3000) break;
    await page.waitForTimeout(2000);
  }
  // 等两个轮询周期，验证不重复追加
  await page.waitForTimeout(18000);
  const r = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    const metas = [...document.querySelectorAll('.ac-msg-meta')].map(e => e.textContent);
    const tokMeta = metas.filter(t => t.includes('↑'));
    const res = await fetch('/agent/api/v1/chat/history?session_id=' + app.sessionId + '&limit=50');
    const j = await res.json();
    const msgs = j.data.messages || [];
    const lastA = [...msgs].reverse().find(m => m.role === 'assistant');
    const domUsers = [...document.querySelectorAll('.ac-msg-user')].length;
    const srvUsers = msgs.filter(m => m.role === 'user').length;
    return {
      domCount: document.querySelectorAll('.ac-msg').length,
      srvCount: msgs.length,
      domUsers, srvUsers,
      tokMeta: tokMeta.slice(-2),
      lastAtoks: lastA ? { i: lastA.input_tokens, o: lastA.output_tokens } : null,
    };
  });
  check('DOM消息数=服务端数（无轮询重复）', r.domCount === r.srvCount, `dom=${r.domCount} srv=${r.srvCount}`);
  check('用户消息数一致', r.domUsers === r.srvUsers, `dom=${r.domUsers} srv=${r.srvUsers}`);
  check('末条助手meta含token', r.tokMeta.length > 0 && /↑[\d.]+k?\s*↓[\d.]+k?/.test(r.tokMeta[r.tokMeta.length-1]||''), JSON.stringify(r.tokMeta.slice(-1)));
  check('服务端input_tokens已写入', r.lastAtoks && (r.lastAtoks.i + r.lastAtoks.o) > 0, JSON.stringify(r.lastAtoks));
  check('零JS错误', errs.length === 0, errs.slice(0,2).join(';'));
  console.log('--- ' + results.filter(x=>x.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(x=>x.ok)?0:1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
