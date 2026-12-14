const { chromium } = require('playwright');
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  const errors = [];
  page.on('pageerror', e => errors.push('PAGEERROR: ' + e.message));
  page.on('console', m => { if (m.type() === 'error') errors.push('CONSOLE: ' + m.text().slice(0, 200)); });
  await page.goto('https://p05113ef3.test.weline.com/agent/frontend/flow', { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForTimeout(4000);
  await page.getByText('长安汉服·网站日常运营-SOP').first().click();
  await page.waitForTimeout(1500);
  await page.getByText('SEO策划').first().click();
  await page.waitForTimeout(1200);

  const vp = page.viewportSize();
  async function openAndMeasure(btnLocator, tag) {
    const btn = btnLocator.first();
    await btn.waitFor({ state: 'visible', timeout: 5000 });
    const rect = await btn.boundingBox();
    console.log(tag, 'btn:', JSON.stringify(rect));
    await btn.click();
    await page.waitForTimeout(500);
    const menu = page.locator('.wmp-menu:not([hidden])').first();
    const mrect = await menu.boundingBox().catch(() => null);
    const mh = await menu.evaluate(el => el.offsetHeight).catch(() => 0);
    console.log(tag, 'menu:', JSON.stringify(mrect), 'offsetH:', mh);
    if (mrect) {
      const ok = mrect.y >= -1 && mrect.y + mrect.height <= vp.height + 1
        && mrect.x >= -1 && mrect.x + mrect.width <= vp.width + 1;
      console.log(tag, 'IN_VIEWPORT:', ok,
        '| bottom gap:', (vp.height - (mrect.y + mrect.height)).toFixed(1),
        '| flipped:', mrect.y + mrect.height > vp.height ? 'NO' : 'check-top=' + mrect.y.toFixed(1));
    } else {
      console.log(tag, 'MENU NOT FOUND/VISIBLE');
    }
    await page.keyboard.press('Escape');
    await page.waitForTimeout(300);
    return mrect;
  }

  // Test 1: chat drawer picker (modelbar sits at drawer bottom -> near viewport bottom)
  const chatBtn = page.locator('.af-node-ai button', { hasText: '角色对话' }).first();
  if (await chatBtn.count()) {
    await chatBtn.click();
    await page.waitForTimeout(1500);
    const drawerOpen = await page.locator('#afChat.open').count();
    console.log('chat drawer open:', drawerOpen > 0);
    await openAndMeasure(page.locator('#afChatModelBar .wmp-btn'), 'CHAT-PICKER');
    await page.locator('#afChatClose').click().catch(() => {});
    await page.waitForTimeout(400);
  } else {
    console.log('CHAT-PICKER: no 角色对话 button');
  }

  // Test 2: node form picker — scroll stage so button sits near viewport bottom
  const nodeBtn = page.locator('.af-nodebox .wmp-btn, .af-nodecard .wmp-btn, .wmp-btn').first();
  if (await nodeBtn.count()) {
    // scroll the picker button to ~40px above viewport bottom inside .af-stage
    await page.evaluate(() => {
      const btn = document.querySelector('.af-stage .wmp-btn') || document.querySelector('.wmp-btn');
      const stage = document.querySelector('.af-stage');
      if (!btn) return;
      const r = btn.getBoundingClientRect();
      const delta = (r.bottom + 40) - window.innerHeight; // want bottom at vh-40
      if (stage) stage.scrollTop += delta; else window.scrollBy(0, delta);
    });
    await page.waitForTimeout(400);
    const r2 = await nodeBtn.boundingBox();
    console.log('NODE-PICKER btn after scroll:', JSON.stringify(r2), 'vh:', vp.height);
    await openAndMeasure(nodeBtn, 'NODE-PICKER');
  } else {
    console.log('NODE-PICKER: no .wmp-btn found');
  }

  console.log('ERRORS:', errors.length ? errors.slice(0, 8).join(' | ') : 'none');
  await browser.close();
})().catch(e => { console.log('FATAL', e.message); process.exit(1); });
