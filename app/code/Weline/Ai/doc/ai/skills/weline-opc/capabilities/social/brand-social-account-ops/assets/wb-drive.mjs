import fs from 'fs';
import pw from '/Users/weline/Project/Official/框架/tests/e2e/node_modules/playwright/index.js';
const { chromium } = pw;

const plan = JSON.parse(fs.readFileSync(process.argv[2] || '/tmp/wb-actions.json', 'utf8'));
const SHOT_DIR = '/tmp/wb-shots';
fs.mkdirSync(SHOT_DIR, { recursive: true });

const browser = await chromium.connectOverCDP('http://127.0.0.1:9222');
const ctx = browser.contexts()[0];

let page = plan.targetOrigin ? ctx.pages().find((p) => p.url().includes(plan.targetOrigin)) : null;
if (!page || plan.newPage) page = await ctx.newPage();
page.setDefaultTimeout(25000);

const log = [];
const reqs = [];

// ---- FedCM auto-picker ----
if (plan.fedcm !== false) {
  const cdp = await ctx.newCDPSession(page);
  cdp.on('FedCm.dialogShown', async (e) => {
    const accts = (e.accounts || []).map((a) => a.email);
    log.push({ fedcmDialog: e.title, accounts: accts });
    try {
      await cdp.send('FedCm.selectAccount', { dialogId: e.dialogId, accountIndex: plan.fedcmIndex || 0 });
      log.push({ fedcmPicked: accts[plan.fedcmIndex || 0] });
    } catch (err) {
      log.push({ fedcmError: String(err).slice(0, 160) });
    }
  });
  try { await cdp.send('FedCm.enable', { enableUi: true }); log.push('fedcm enabled'); }
  catch (e) { log.push({ fedcmEnableError: String(e).slice(0, 160) }); }
}

page.on('request', (r) => {
  const u = r.url();
  if (/signup|register|create|oauth|graphql|api\/v\d|accounts\.google/i.test(u) && !/recaptcha|gstatic|rubicon|ns1p|doubleclick|pinimg|segment|sentry|datadog/i.test(u)) {
    reqs.push(r.method() + ' ' + r.url().slice(0, 170));
  }
});

async function boxOfText(t) {
  return page.evaluate((tt) => {
    for (const e of document.querySelectorAll('*')) {
      if ((e.innerText || '').trim() === tt) {
        const r = e.getBoundingClientRect();
        if (r.width > 2 && r.height > 2) return { x: r.x + r.width / 2, y: r.y + r.height / 2 };
      }
    }
    return null;
  }, t);
}

async function doStep(s) {
  try {
    if (s.type === 'goto') await page.goto(s.url, { waitUntil: 'domcontentloaded', timeout: 60000 });
    else if (s.type === 'wait') await page.waitForTimeout(s.ms || 2000);
    else if (s.type === 'clickText') {
      const b = await boxOfText(s.text);
      if (b) { await page.mouse.click(b.x, b.y); log.push({ clickedText: s.text, at: b }); }
      else log.push({ clickTextNotFound: s.text });
    } else if (s.type === 'clickContains') {
      const b = await page.evaluate((tt) => {
        for (const e of document.querySelectorAll('a,button,div[role=button],span')) {
          if ((e.innerText || '').includes(tt)) { const r = e.getBoundingClientRect(); if (r.width > 2 && r.height > 2) return { x: r.x + r.width / 2, y: r.y + r.height / 2, t: e.innerText.trim().slice(0, 40) }; }
        }
        return null;
      }, s.text);
      if (b) { await page.mouse.click(b.x, b.y); log.push({ clickedContains: b }); }
      else log.push({ clickContainsNotFound: s.text });
    } else if (s.type === 'clickCoords') {
      await page.mouse.click(s.x, s.y);
      log.push({ clickedCoords: [s.x, s.y] });
    } else if (s.type === 'clickSel') await page.locator(s.sel).first().click();
    else if (s.type === 'fillSel') await page.locator(s.sel).first().fill(s.value);
    else if (s.type === 'fillLabel') await page.getByLabel(s.label, { exact: !!s.exact }).first().fill(s.value);
    else if (s.type === 'fillPh') await page.getByPlaceholder(s.ph).first().fill(s.value);
    else if (s.type === 'fillNth') {
      const els = page.locator(s.sel);
      log.push({ count: await els.count() });
      await els.nth(s.n).fill(s.value);
    } else if (s.type === 'select') {
      await page.locator(s.sel).first().selectOption(s.value);
      log.push({ selected: s.sel, value: s.value });
    } else if (s.type === 'setFile') {
      await page.locator(s.sel).first().setInputFiles(s.path);
      log.push({ setFile: s.sel, path: s.path });
    } else if (s.type === 'fileChooser') {
      const [fc] = await Promise.all([
        page.waitForEvent('filechooser', { timeout: 20000 }),
        (async () => { const b = await boxOfText(s.text); if (b) await page.mouse.click(b.x, b.y); else await page.getByText(s.text, { exact: true }).first().click(); })(),
      ]);
      await fc.setFiles(s.path);
      log.push({ fileChosen: s.path });
    } else if (s.type === 'press') await page.keyboard.press(s.key);
    else if (s.type === 'eval') log.push({ evalResult: await page.evaluate(s.js) });
    else if (s.type === 'snap') await snap(s.tag || 'step');
    else log.push({ unknownStep: s });
  } catch (e) {
    log.push({ step: s, error: String(e).split('\n')[0].slice(0, 260) });
  }
}

async function snap(tag) {
  const text = await page.evaluate(() => (document.body ? document.body.innerText : '')).catch(() => '');
  const els = await page.evaluate(() => {
    const out = []; const seen = new Set();
    for (const el of document.querySelectorAll('a,button,input,textarea,[role=button],[role=link]')) {
      const r = el.getBoundingClientRect();
      if (r.width < 2 || r.height < 2) continue;
      const t = (el.innerText || el.value || el.getAttribute('aria-label') || el.placeholder || '').trim().replace(/\s+/g, ' ').slice(0, 60);
      if (!t || seen.has(t)) continue; seen.add(t);
      out.push({ tag: el.tagName.toLowerCase(), type: el.type || '', t });
      if (out.length > 60) break;
    }
    return out;
  }).catch(() => []);
  const file = `${SHOT_DIR}/${tag}.png`;
  await page.screenshot({ path: file }).catch(() => {});
  log.push({ tag, url: page.url(), title: await page.title().catch(() => ''), shot: file, text: text.replace(/\n{2,}/g, '\n').slice(0, 2200), els });
}

await page.bringToFront().catch(() => {});
if (plan.url) { try { await page.goto(plan.url, { waitUntil: 'domcontentloaded', timeout: 60000 }); } catch (e) { log.push({ gotoError: String(e).split('\n')[0] }); } }
if (plan.wait) await page.waitForTimeout(plan.wait);
for (const s of plan.steps || []) await doStep(s);
if (plan.shotTag !== false) await snap(plan.shotTag || 'final');

for (const l of log) console.log(JSON.stringify(l).slice(0, 2400));
if (reqs.length) console.log('REQS:\n' + [...new Set(reqs)].slice(0, 18).join('\n'));
await browser.close();
