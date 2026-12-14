const { chromium } = require('playwright');
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext()).newPage();
  const reqs = [];
  page.on('request', r => { if (/modules\.js|agent-(flow|chat)\.js/.test(r.url())) reqs.push(r.url()); });
  page.on('response', async r => { if (/modules\.js/.test(r.url())) { const t = await r.text().catch(()=>''); if (/agent-flow/.test(t)) console.log('MANIFEST', r.url(), '→', (t.match(/agent-flow\.js\?v=[^"']*/)||['?'])[0], (t.match(/agent-chat\.js\?v=[^"']*/)||['?'])[0]); } });
  await page.goto('https://p05113ef3.test.weline.com/agent/frontend/flow', { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForTimeout(5000);
  console.log('REQS:', JSON.stringify(reqs.slice(0,10), null, 1));
  const ok = await page.evaluate(() => typeof window.FlowApp !== 'undefined' || !!document.querySelector('#agentFlowApp'));
  console.log('appMounted:', ok);
  await browser.close();
})();
