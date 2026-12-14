const { chromium } = require('playwright');
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext()).newPage();
  const errs = [];
  page.on('pageerror', e => errs.push(e.message));
  await page.goto('https://p05113ef3.test.weline.com/agent/frontend/chat', { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp')||{}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(1500);
  // 新会话避免污染
  await page.evaluate(() => document.getElementById('agentChatApp').__agentChatApp.newChat());
  await page.locator('#agentInput').fill('回复一个字：好');
  await page.locator('#agentSend').click();
  const t0 = Date.now();
  while (Date.now() - t0 < 90000) {
    const st = await page.evaluate(() => {
      const a = document.getElementById('agentChatApp').__agentChatApp;
      const last = [...document.querySelectorAll('.ac-msg')].pop();
      return { sending: a.sending, last: last ? last.className + '|' + (last.textContent||'').slice(0,80) : '' };
    });
    if (!st.sending && Date.now() - t0 > 3000) { console.log(JSON.stringify(st)); break; }
    await page.waitForTimeout(2000);
  }
  console.log('errs:', errs.slice(0,3));
  await browser.close();
})();
