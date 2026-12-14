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
  await page.waitForTimeout(1500);
  await page.evaluate(() => document.getElementById('agentChatApp').__agentChatApp.openSession(2020));
  await page.waitForTimeout(2500);
  await page.locator('#agentInput').fill('/usage');
  await page.locator('#agentSend').click();
  await page.waitForTimeout(2500);
  const txt = await page.evaluate(() => document.body.textContent);
  check('/usage 输出用量统计', /用量|tokens|调用/.test(txt), txt.match(/本会话用量[^\n]{0,80}/)?.[0] || 'not found');
  check('零JS错误', errs.length === 0, errs.slice(0,2).join(';'));
  console.log('--- ' + results.filter(x=>x.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(x=>x.ok)?0:1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
