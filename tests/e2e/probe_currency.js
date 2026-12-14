const { chromium } = require('@playwright/test');
(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  const logs = [];
  page.on('console', m => { if (m.type() === 'error' || m.type() === 'warning') logs.push(`[${m.type()}] ${m.text().slice(0,300)}`); });
  page.on('pageerror', e => logs.push(`[pageerror] ${String(e).slice(0,300)}`));
  page.on('requestfailed', r => logs.push(`[reqfail] ${r.url().slice(0,160)} ${r.failure()?.errorText}`));
  page.on('response', r => { if (r.status() >= 400) logs.push(`[http${r.status()}] ${r.url().slice(0,160)}`); });
  await page.goto('https://p05113ef3.test.weline.com/currency', { waitUntil: 'domcontentloaded', timeout: 90000 });
  await page.waitForTimeout(4000);
  const info = await page.evaluate(() => {
    const t = document.querySelector('.w-currency-switcher__trigger');
    const island = document.querySelector('[data-weline-chrome-island="currency-switcher"]');
    return {
      trigger: !!t, island: !!island,
      expanded: t?.getAttribute('aria-expanded'),
      welineUi: typeof window.WelineUI !== 'undefined' || typeof window.weline !== 'undefined',
      keys: Object.keys(window).filter(k => /weline|Weline/i.test(k)).slice(0,20),
      menuHidden: document.querySelector('[data-w-menu-panel]')?.hasAttribute('hidden'),
    };
  });
  console.log('INFO', JSON.stringify(info));
  const trig = page.locator('.w-currency-switcher__trigger:visible').first();
  await trig.click().catch(e => console.log('CLICK ERR', String(e).slice(0,200)));
  await page.waitForTimeout(1500);
  const after = await page.evaluate(() => ({
    expanded: document.querySelector('.w-currency-switcher__trigger')?.getAttribute('aria-expanded'),
    panelHidden: document.querySelector('[data-w-menu-panel]')?.hasAttribute('hidden'),
  }));
  console.log('AFTER', JSON.stringify(after));
  console.log('LOGS', logs.length ? logs.slice(0,25).join('\n') : '(none)');
  await browser.close();
})();
