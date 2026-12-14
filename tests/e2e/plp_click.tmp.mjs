import { chromium } from 'playwright';
import { readFileSync } from 'fs';
const ROOT = '/Users/weline/Project/Official/框架';
const secret = readFileSync(`${ROOT}/generated/framework/fpc_pierce_secret`, 'utf8').trim();
const BASE = 'https://p05113ef3.test.weline.com';
const browser = await chromium.launch();
const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 } });
const page = await ctx.newPage();
page.on('console', m => { if (m.type() === 'error') console.log('CONSOLE-ERR:', m.text().slice(0,150)); });
await ctx.addInitScript(() => { Object.defineProperty(navigator, 'webdriver', { get: () => undefined, configurable: true }); });
try { const cdp = await ctx.newCDPSession(page); await cdp.send('Network.enable'); await cdp.send('Network.setCacheDisabled', { cacheDisabled: true }); } catch {}
await page.goto(`${BASE}/products?w_fpc_pierce=${secret}&_wb_nc=${Date.now()}`, { waitUntil: 'domcontentloaded', timeout: 90000 });
await page.waitForFunction(() => { try { if (String(sessionStorage.getItem('weline.storefront_last_aligned_anchor')||'') !== '') return true; return new URL(location.href).searchParams.get('w_pg') !== null; } catch { return false; } }, null, { timeout: 60000 });
await page.waitForTimeout(3000);

// find filter button for 晋制 under hanfu_chao_dai and price 0-99
const clicked = await page.evaluate(() => {
  const log = [];
  // price filter
  const priceBtn = document.querySelector('[data-listing-filter="price"][data-filter-value="0-99"]');
  if (priceBtn) { priceBtn.click(); log.push('price clicked'); } else log.push('price btn NOT FOUND');
  return log;
});
console.log('step1:', clicked);
await page.waitForTimeout(2500);
const mid = await page.evaluate(() => ({
  url: location.href,
  count: document.querySelector('[data-listing-count]')?.textContent?.trim(),
  gridCards: document.querySelectorAll('[data-listing-grid] .weline-product-card, [data-listing-grid] article').length,
  stageHtml: (document.querySelector('[data-listing-stage]')?.innerHTML || '').slice(0, 200),
}));
console.log('after price:', JSON.stringify(mid));

// now click 晋制 attr filter
const clicked2 = await page.evaluate(() => {
  const btns = [...document.querySelectorAll('[data-listing-filter="attr"][data-filter-code="hanfu_chao_dai"]')];
  const target = btns.find(b => (b.getAttribute('data-filter-value')||'').includes('晋制'));
  if (target) { target.click(); return 'clicked ' + target.getAttribute('data-filter-value'); }
  return 'NOT FOUND values=' + btns.map(b=>b.getAttribute('data-filter-value')).join(',');
});
console.log('step2:', clicked2);
await page.waitForTimeout(3000);
const fin = await page.evaluate(() => {
  const stage = document.querySelector('[data-listing-stage]');
  const grid = stage?.querySelector('[data-listing-grid]') || document.querySelector('.product-storefront__grid, .products-grid');
  const cards = grid ? [...grid.querySelectorAll('.weline-product-card, article[data-product-id]')] : [];
  const r = cards[0]?.getBoundingClientRect();
  const gcs = grid ? getComputedStyle(grid) : null;
  return {
    url: location.href,
    count: document.querySelector('[data-listing-count]')?.textContent?.trim(),
    cardCount: cards.length,
    gridClass: grid?.className,
    gridCols: gcs?.gridTemplateColumns,
    firstCard: r ? { w: Math.round(r.width), h: Math.round(r.height) } : null,
    gridW: grid ? Math.round(grid.getBoundingClientRect().width) : null,
    empty: !!stage?.querySelector('[data-listing-empty]'),
  };
});
console.log('final:', JSON.stringify(fin, null, 2));
await page.screenshot({ path: '/tmp/plp-after-filter.png', fullPage: false });
await browser.close();
