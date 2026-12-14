const { chromium } = require('@playwright/test');
const fs = require('fs');
const SECRET = fs.readFileSync('/tmp/pierce.txt','utf8').trim();
(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  const nc = Date.now();
  await page.goto(`https://p05113ef3.test.weline.com/currency?w_fpc_pierce=${SECRET}&_wb_nc=${nc}`, { waitUntil: 'domcontentloaded', timeout: 90000 });
  await page.waitForTimeout(3000);
  const trig = page.locator('.w-currency-switcher__trigger:visible').first();
  await trig.click();
  // poll for expanded up to 15s (module load + replay)
  let expanded = 'false';
  for (let i = 0; i < 30; i++) {
    await page.waitForTimeout(500);
    expanded = await page.evaluate(() => document.querySelector('.w-currency-switcher__trigger')?.getAttribute('aria-expanded'));
    if (expanded === 'true') break;
  }
  const panelHidden = await page.evaluate(() => document.querySelector('[data-w-menu-panel]')?.hasAttribute('hidden'));
  console.log('EXPANDED', expanded, 'PANEL_HIDDEN', panelHidden);
  if (expanded === 'true') {
    // click USD or CNY option
    const menu = await page.evaluate(() => document.querySelector('.w-currency-switcher__trigger')?.getAttribute('aria-controls'));
    const opts = await page.evaluate((mid) => Array.from(document.querySelectorAll(`#${mid} [data-currency-option]`)).map(o => o.getAttribute('data-currency')), menu);
    console.log('OPTIONS', JSON.stringify(opts));
    const cur = await page.evaluate(() => document.querySelector('.w-currency-switcher__trigger .current-currency')?.textContent?.trim());
    const target = /USD/.test(cur||'') ? 'CNY' : 'USD';
    await page.locator(`#${menu} [data-currency-option][data-currency="${target}"]`).click();
    await page.waitForTimeout(3000);
    console.log('URL_AFTER', page.url());
    console.log('TRIGGER_TEXT', await page.evaluate(() => document.querySelector('.w-currency-switcher__trigger')?.textContent?.trim()));
  }
  await browser.close();
})();
