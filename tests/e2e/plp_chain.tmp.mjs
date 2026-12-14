import { chromium } from 'playwright';
import { readFileSync } from 'fs';
const ROOT = '/Users/weline/Project/Official/框架';
const secret = readFileSync(`${ROOT}/generated/framework/fpc_pierce_secret`, 'utf8').trim();
const browser = await chromium.launch();
const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 } });
const page = await ctx.newPage();
await ctx.addInitScript(() => { Object.defineProperty(navigator, 'webdriver', { get: () => undefined, configurable: true }); });
try { const cdp = await ctx.newCDPSession(page); await cdp.send('Network.enable'); await cdp.send('Network.setCacheDisabled', { cacheDisabled: true }); } catch {}
await page.goto(`https://p05113ef3.test.weline.com/products?w_fpc_pierce=${secret}&_wb_nc=${Date.now()}`, { waitUntil: 'domcontentloaded', timeout: 90000 });
await page.waitForFunction(() => { try { if (String(sessionStorage.getItem('weline.storefront_last_aligned_anchor')||'') !== '') return true; return new URL(location.href).searchParams.get('w_pg') !== null; } catch { return false; } }, null, { timeout: 60000 });
await page.waitForTimeout(3000);
// apply filters quickly via URL params (SSR-filtered path) — but that gives empty; instead click like before? Use direct BinQuery via UI clicks is slow; instead measure the UNFILTERED grid parent chain first, then decide.
const chain = await page.evaluate(() => {
  const grid = document.querySelector('[data-storefront-listing] [data-listing-stage] [data-listing-grid], [data-listing-grid]');
  if (!grid) return { err: 'no grid' };
  const out = [];
  let el = grid;
  for (let i = 0; i < 8 && el; i++) {
    const cs = getComputedStyle(el);
    out.push({
      tag: el.tagName.toLowerCase(),
      cls: (el.className || '').toString().slice(0, 80),
      w: Math.round(el.getBoundingClientRect().width),
      display: cs.display,
      gtc: cs.gridTemplateColumns.slice(0, 80),
    });
    el = el.parentElement;
  }
  return out;
});
console.log(JSON.stringify(chain, null, 1));
await browser.close();
