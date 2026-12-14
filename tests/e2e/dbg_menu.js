const { chromium } = require('playwright');
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext()).newPage();
  const errs = [];
  page.on('pageerror', e => errs.push(e.message));
  await page.goto('https://p05113ef3.test.weline.com/agent/frontend/chat', { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp')||{}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(1500);
  const info = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    await new Promise(res => { app.loadSessions(); setTimeout(res, 1500); });
    return (app._sessions||[]).map(x => ({id:x.session_id, t:(x.title||'∅').slice(0,36)}));
  });
  console.log(JSON.stringify(info, null, 0));
  console.log('JSERR:', errs.length);
  await browser.close();
})().catch(e => { console.log('FATAL', e); process.exit(1); });
