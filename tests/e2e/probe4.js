const { chromium } = require('@playwright/test');
(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  const reqs = [];
  page.on('request', r => { if (/weline-ui|choice|currency/.test(r.url())) reqs.push(r.url().slice(0,140)); });
  page.on('requestfailed', r => reqs.push('FAIL ' + r.url().slice(0,140)));
  page.on('console', m => { if (m.type()==='error') reqs.push('CONSOLE ' + m.text().slice(0,200)); });
  page.on('pageerror', e => reqs.push('PAGEERR ' + String(e).slice(0,200)));
  await page.goto('https://p05113ef3.test.weline.com/currency', { waitUntil: 'domcontentloaded', timeout: 90000 });
  await page.waitForTimeout(3000);
  // manually dispatch pointerdown on trigger to simulate intent
  await page.evaluate(() => {
    const t = document.querySelector('.w-currency-switcher__trigger');
    t.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true }));
  });
  await page.waitForTimeout(4000);
  const st = await page.evaluate(() => ({
    ui: typeof window.Weline?.UI,
    uiRuntimeId: window.Weline?.UI?.__runtimeId,
    loadFn: typeof window.Weline?.load,
  }));
  console.log('STATE', JSON.stringify(st));
  console.log('REQS', reqs.slice(0,20));
  await browser.close();
})();
