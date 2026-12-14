const { chromium } = require('playwright');
const BASE = 'https://p05113ef3.test.weline.com';
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext({ viewport:{width:1440,height:900} })).newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.goto(BASE + '/agent/frontend/team', { waitUntil:'domcontentloaded', timeout:30000 });
  await page.waitForTimeout(4000);
  await page.screenshot({ path: '/tmp/ux_team.png' });
  // 收集页面关键元素状态
  const info = await page.evaluate(() => {
    const t = document.body.innerText.slice(0, 1500);
    const btns = [...document.querySelectorAll('button')].map(b => (b.textContent||'').trim()).filter(Boolean).slice(0,30);
    return { text: t, btns };
  });
  console.log('BTNS:', JSON.stringify(info.btns));
  console.log('TEXT:', info.text.slice(0, 800));
  console.log('JS errors:', JSON.stringify(errors));
  await browser.close();
})();
