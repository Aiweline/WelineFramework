const { chromium } = require('@playwright/test');
(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  const fails = [];
  page.on('requestfailed', r => fails.push(r.url()));
  page.on('response', r => { if (r.status() >= 400) fails.push(r.status() + ' ' + r.url()); });
  await page.goto('https://p05113ef3.test.weline.com/currency', { waitUntil: 'domcontentloaded', timeout: 90000 });
  await page.waitForTimeout(5000);
  const info = await page.evaluate(() => ({
    WelineUI: typeof window.Weline?.UI,
    WelineCurrency: typeof window.WelineCurrency,
    WelineModulesConfig: Object.keys(window.WelineModulesConfig?.modules || {}),
    loadedScripts: Array.from(document.scripts).map(s => s.src).filter(s => /currency|ui|choice|menu/i.test(s)),
    triggerCount: document.querySelectorAll('.w-currency-switcher__trigger').length,
    inViewport: (() => { const t = document.querySelector('.w-currency-switcher__trigger'); if (!t) return null; const r = t.getBoundingClientRect(); return { x: Math.round(r.x), y: Math.round(r.y), w: Math.round(r.width) }; })(),
  }));
  console.log(JSON.stringify(info, null, 1));
  console.log('FAILED_REQS', fails.slice(0, 15));
  await browser.close();
})();
