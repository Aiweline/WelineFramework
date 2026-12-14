const { chromium } = require('playwright');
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
  // 点击「继续」→ 应填入 input 并发送（sending=true 或 input 被清空）
  const r = await page.evaluate(() => {
    const wrap = [...document.querySelectorAll('.ac-msg')].find(w => w.dataset.messageId === '7655');
    const btn = wrap && [...wrap.querySelectorAll('.ac-act')].find(b => b.textContent.includes('继续'));
    if (!btn) return { clicked: false };
    btn.click();
    return { clicked: true };
  });
  await page.waitForTimeout(800);
  const st = await page.evaluate(() => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    return { sending: app.sending, input: document.getElementById('agentInput').value };
  });
  console.log(JSON.stringify({ r, st, errs }));
  await browser.close();
})();
