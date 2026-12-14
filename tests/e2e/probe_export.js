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
  // /export 触发下载
  const dl = page.waitForEvent('download', { timeout: 15000 }).catch(() => null);
  await page.locator('#agentInput').fill('/export');
  await page.locator('#agentSend').click();
  const download = await dl;
  check('/export 触发 MD 下载', !!download, download ? download.suggestedFilename() : 'no download');
  if (download) {
    const path = await download.path();
    const fs = require('fs');
    const content = fs.readFileSync(path, 'utf8');
    check('导出内容含会话消息', content.length > 50 && /ping|智能体|用户/i.test(content), 'len=' + content.length);
  }
  check('零JS错误', errs.length === 0, errs.slice(0,2).join(';'));
  console.log('--- ' + results.filter(x=>x.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(x=>x.ok)?0:1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
