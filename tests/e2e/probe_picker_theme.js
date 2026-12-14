const { chromium } = require('playwright');
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  const errors = [];
  page.on('pageerror', e => errors.push('PAGEERROR: ' + e.message));
  await page.goto('https://p05113ef3.test.weline.com/agent/frontend/flow', { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForTimeout(4000);
  await page.getByText('长安汉服·网站日常运营-SOP').first().click();
  await page.waitForTimeout(1500);
  await page.getByText('SEO策划').first().click();
  await page.waitForTimeout(1200);

  async function measure(btnLocator, tag) {
    const btn = btnLocator.first();
    await btn.waitFor({ state: 'visible', timeout: 5000 });
    const info = await btn.evaluate(el => {
      const r = el.getBoundingClientRect();
      const root = el.closest('.wmp-root');
      const rr = root ? root.getBoundingClientRect() : null;
      const cs = getComputedStyle(el);
      return {
        btnW: Math.round(r.width), rootW: rr ? Math.round(rr.width) : null,
        btnBg: cs.backgroundColor, btnColor: cs.color,
        rootParentW: root && root.parentElement ? Math.round(root.parentElement.getBoundingClientRect().width) : null,
        label: el.querySelector('.wmp-label') ? el.querySelector('.wmp-label').textContent : '',
      };
    });
    console.log(tag, JSON.stringify(info));
    await btn.click();
    await page.waitForTimeout(500);
    const menuInfo = await page.locator('.wmp-menu:not([hidden])').first().evaluate(el => {
      const cs = getComputedStyle(el);
      const r = el.getBoundingClientRect();
      return { menuBg: cs.backgroundColor, menuW: Math.round(r.width), menuH: Math.round(r.height),
               top: Math.round(r.top), bottom: Math.round(r.bottom), vh: innerHeight };
    }).catch(() => null);
    console.log(tag, 'menu:', JSON.stringify(menuInfo));
    await page.keyboard.press('Escape');
    await page.waitForTimeout(300);
  }

  // chat drawer picker
  const chatBtn = page.locator('.af-node-ai button', { hasText: '角色对话' }).first();
  if (await chatBtn.count()) {
    await chatBtn.click();
    await page.waitForTimeout(1500);
    await measure(page.locator('#afChatModelBar .wmp-btn'), 'CHAT');
    await page.locator('#afChatClose').click().catch(() => {});
    await page.waitForTimeout(400);
  }
  // node form picker (scope to stage to avoid matching chat one)
  const nodeBtn = page.locator('.af-stage .wmp-btn').first();
  if (await nodeBtn.count()) {
    await measure(nodeBtn, 'NODE');
  } else {
    console.log('NODE: no .wmp-btn in stage');
  }
  console.log('ERRORS:', errors.length ? errors.slice(0, 6).join(' | ') : 'none');
  await browser.close();
})().catch(e => { console.log('FATAL', e.message); process.exit(1); });
