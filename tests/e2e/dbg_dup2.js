const { chromium } = require('playwright');
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext()).newPage();
  await page.goto('https://p05113ef3.test.weline.com/agent/frontend/chat', { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp')||{}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(1200);
  // 打开既有会话 1980（有历史 → _lastMsgId>0 → poll 生效）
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
  // 回合结束后再等一个轮询周期(8s)+，不刷新页面
  await page.waitForTimeout(10000);
  const r = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    const dom = [...document.querySelectorAll('.ac-msg')].map(m => (m.className.includes('user')?'U':'A') + '|' + (m.textContent||'').replace(/\s+/g,'').slice(0,25));
    const res = await fetch('/agent/api/v1/chat/history?session_id=' + app.sessionId + '&limit=50');
    const j = await res.json();
    return { sid: app.sessionId, domCount: dom.length, srvCount: (j.data.messages||[]).length, dom, srvRoles: (j.data.messages||[]).map(m=>m.role) };
  });
  console.log('before='+before, JSON.stringify(r, null, 1));
  await browser.close();
})();
