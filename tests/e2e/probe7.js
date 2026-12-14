const { chromium } = require('@playwright/test');
const fs = require('fs');
const SECRET = fs.readFileSync('/tmp/pierce.txt','utf8').trim();
(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  page.on('console', m => { if (m.type()==='error') console.log('CONS_ERR', m.text().slice(0,200)); });
  page.on('pageerror', e => console.log('PAGEERR', String(e).slice(0,200)));
  page.on('framenavigated', f => { if (f===page.mainFrame()) console.log('NAV', f.url().slice(0,140)); });
  const nc = Date.now();
  await page.goto(`https://p05113ef3.test.weline.com/currency?w_fpc_pierce=${SECRET}&_wb_nc=${nc}`, { waitUntil: 'domcontentloaded', timeout: 90000 });
  await page.waitForTimeout(3000);
  const trig = page.locator('.w-currency-switcher__trigger:visible').first();
  await trig.click();
  // wait for menu component ready + open
  await page.waitForFunction(() => document.querySelector('.w-currency-switcher__trigger')?.getAttribute('aria-expanded')==='true', null, {timeout:20000}).catch(()=>console.log('OPEN_TIMEOUT'));
  const menu = await page.evaluate(() => document.querySelector('.w-currency-switcher__trigger')?.getAttribute('aria-controls'));
  console.log('MENU_ID', menu);
  const panelInfo = await page.evaluate((mid) => {
    const p = document.getElementById(mid);
    return p ? {hidden:p.hidden, rect:(()=>{const r=p.getBoundingClientRect();return {x:Math.round(r.x),y:Math.round(r.y),w:Math.round(r.width),h:Math.round(r.height)}})(), inBody: p.parentElement===document.body} : null;
  }, menu);
  console.log('PANEL', JSON.stringify(panelInfo));
  const opts = await page.evaluate((mid) => Array.from(document.querySelectorAll(`#${mid} [data-currency-option]`)).map(o=>({c:o.getAttribute('data-currency'),hidden:o.hidden})), menu);
  console.log('OPTS', JSON.stringify(opts));
  const target = opts.find(o=>o.c==='CNY'&&!o.hidden) ? 'CNY' : opts.find(o=>!o.hidden)?.c;
  console.log('TARGET', target);
  await page.locator(`#${menu} [data-currency-option][data-currency="${target}"]`).click();
  await page.waitForTimeout(4000);
  console.log('FINAL_URL', page.url());
  console.log('FINAL_TRIGGER', await page.evaluate(() => document.querySelector('.w-currency-switcher__trigger')?.textContent?.trim()));
  await browser.close();
})();
