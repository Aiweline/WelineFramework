const { chromium } = require('playwright');
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext()).newPage();
  await page.goto('https://p05113ef3.test.weline.com/agent/frontend/chat', { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp')||{}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(1200);
  await page.evaluate(() => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    app.newChat();
    const sel = document.getElementById('agentModelSelect');
    if (sel && [...sel.options].some(o => o.value === 'auto/glm-5.3-flash')) { sel.value = 'auto/glm-5.3-flash'; sel.dispatchEvent(new Event('change')); }
  });
  await page.locator('#agentInput').fill('只回复「好」一个字');
  await page.locator('#agentSend').click();
  // 等回合完成
  const t0 = Date.now();
  while (Date.now() - t0 < 120000) {
    const busy = await page.evaluate(() => document.getElementById('agentChatApp').__agentChatApp.sending);
    if (!busy && Date.now() - t0 > 3000) break;
    await page.waitForTimeout(2000);
  }
  await page.waitForTimeout(2000);
  const r = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    const dom = [...document.querySelectorAll('.ac-msg')].map(m => m.className.replace('ac-msg ','') + '|' + (m.textContent||'').slice(0,30));
    const res = await fetch('/agent/api/v1/chat/history?session_id=' + app.sessionId + '&limit=50');
    const j = await res.json();
    const srv = (j.data.messages||[]).map(m => m.role);
    return { sid: app.sessionId, domCount: dom.length, srvCount: srv.length, dom, srv };
  });
  console.log(JSON.stringify(r, null, 1));
  await browser.close();
})();
