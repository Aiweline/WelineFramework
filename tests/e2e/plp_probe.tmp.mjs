import { chromium } from 'playwright';
import { readFileSync } from 'fs';
const ROOT = '/Users/weline/Project/Official/框架';
const secret = readFileSync(`${ROOT}/generated/framework/fpc_pierce_secret`, 'utf8').trim();
const URL = `https://p05113ef3.test.weline.com/products?w_fpc_pierce=${secret}&price=0-99&af_hanfu_chao_dai=%E6%99%8B%E5%88%B6&_wb_nc=${Date.now()}`;
const browser = await chromium.launch();
const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 } });
const page = await ctx.newPage();
await ctx.addInitScript(() => { Object.defineProperty(navigator, 'webdriver', { get: () => undefined, configurable: true }); });
try { const cdp = await ctx.newCDPSession(page); await cdp.send('Network.enable'); await cdp.send('Network.setCacheDisabled', { cacheDisabled: true }); } catch {}
await page.goto(URL, { waitUntil: 'domcontentloaded', timeout: 90000 });
await page.waitForTimeout(6000); // let JS filters apply
const info = await page.evaluate(() => {
  const grid = document.querySelector('.products-layout__container--catalog .products-grid, .products-layout__container--catalog [data-testid="storefront-products-grid"], .products-grid.columns-4');
  const cards = grid ? [...grid.children].filter(el => el.matches('.weline-product-card, .product-card, article')) : [];
  const count = document.querySelector('[data-listing-count]')?.textContent?.trim();
  const first = cards[0];
  const r = first?.getBoundingClientRect();
  const gcs = grid ? getComputedStyle(grid) : null;
  return {
    url: location.href,
    gridClass: grid?.className,
    cardCount: cards.length,
    countText: count,
    gridCols: gcs?.gridTemplateColumns,
    cardRect: r ? { w: Math.round(r.width), h: Math.round(r.height), x: Math.round(r.x) } : null,
    gridRect: grid ? { w: Math.round(grid.getBoundingClientRect().width) } : null,
  };
});
console.log(JSON.stringify(info, null, 2));
await page.screenshot({ path: '/tmp/plp-filtered.png' });
await browser.close();
