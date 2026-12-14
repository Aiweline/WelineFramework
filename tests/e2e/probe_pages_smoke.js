const { chromium } = require('playwright');
const results = [];
function check(name, ok, detail) { results.push({name,ok:!!ok}); console.log((ok?'PASS':'FAIL')+' | '+name+(detail?' | '+detail:'')); }
(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext();
  const page = await ctx.newPage();
  const errs = [];
  page.on('pageerror', e => errs.push(e.message));
  for (const [name, url, sel] of [
    ['flow', 'https://p05113ef3.test.weline.com/agent/frontend/flow', '#agentFlowApp, .af-stage, [id*=flow]'],
    ['team', 'https://p05113ef3.test.weline.com/agent/frontend/team', '.tm-wrap, [id*=team], main'],
  ]) {
    errs.length = 0;
    await page.goto(url, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(3000);
    const has = await page.evaluate(s => !!document.querySelector(s), sel);
    check(name + ' 页渲染', has);
    check(name + ' 页零JS错误', errs.length === 0, errs.slice(0,2).join(';'));
  }
  console.log('--- ' + results.filter(x=>x.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(x=>x.ok)?0:1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
