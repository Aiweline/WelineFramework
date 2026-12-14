const { chromium } = require('@playwright/test');
const fs = require('fs');
const SECRET = fs.readFileSync('/tmp/pierce.txt','utf8').trim();
(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  page.on('pageerror', e => console.log('PAGEERR', String(e).slice(0,300)));
  page.on('console', m => { if (m.type()==='error'||m.type()==='warning') console.log('CONS', m.type(), m.text().slice(0,200)); });
  const nc = Date.now();
  await page.goto(`https://p05113ef3.test.weline.com/currency?w_fpc_pierce=${SECRET}&_wb_nc=${nc}`, { waitUntil: 'domcontentloaded', timeout: 90000 });
  await page.waitForTimeout(2500);
  // verify served weline.js contains replay code
  const hasReplay = await page.evaluate(async () => {
    const scripts = Array.from(document.scripts).map(s=>s.src).filter(s=>/weline\.js/.test(s));
    if (!scripts.length) return 'no-script';
    const t = await (await fetch(scripts[0])).text();
    return t.includes('pendingComponentActivation') ? 'HAS_REPLAY' : 'OLD_JS';
  });
  console.log('JS_CHECK', hasReplay);
  // synthetic pointerdown + click like a real user
  await page.evaluate(() => {
    const t = document.querySelector('.w-currency-switcher__trigger');
    t.dispatchEvent(new PointerEvent('pointerdown', {bubbles:true}));
    t.dispatchEvent(new MouseEvent('click', {bubbles:true, cancelable:true, view:window}));
  });
  for (let i=0;i<20;i++){ await page.waitForTimeout(500);
    const st = await page.evaluate(() => ({ui:!!window.Weline?.UI, exp:document.querySelector('.w-currency-switcher__trigger')?.getAttribute('aria-expanded')}));
    if (st.exp==='true'){ console.log('OPENED at', (i+1)*500,'ms', JSON.stringify(st)); break; }
    if(i===19) console.log('NEVER', JSON.stringify(st));
  }
  await browser.close();
})();
