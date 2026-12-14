const { chromium } = require('@playwright/test');
(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  await page.goto('https://p05113ef3.test.weline.com/currency', { waitUntil: 'domcontentloaded', timeout: 90000 });
  await page.waitForTimeout(3000);
  const trig = page.locator('.w-currency-switcher__trigger:visible').first();
  await trig.click();
  await page.waitForTimeout(2500);
  const st1 = await page.evaluate(() => ({ ui: !!window.Weline?.UI, expanded: document.querySelector('.w-currency-switcher__trigger')?.getAttribute('aria-expanded') }));
  console.log('after click1+2.5s', JSON.stringify(st1));
  await trig.click();
  await page.waitForTimeout(1200);
  const st2 = await page.evaluate(() => ({ expanded: document.querySelector('.w-currency-switcher__trigger')?.getAttribute('aria-expanded'), panelHidden: document.querySelector('[data-w-menu-panel]')?.hasAttribute('hidden') }));
  console.log('after click2', JSON.stringify(st2));
  await browser.close();
})();
