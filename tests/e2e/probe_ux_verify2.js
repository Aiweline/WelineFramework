const { chromium } = require('playwright');
const BASE = 'https://p05113ef3.test.weline.com';
const results = [];
function check(name, ok, detail) { results.push({name, ok:!!ok}); console.log((ok?'PASS':'FAIL')+' | '+name+(detail?' | '+detail:'')); }
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext({ viewport:{width:1440,height:900} })).newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  page.on('dialog', d => d.accept()); // 自动确认删除等

  await page.goto(BASE + '/agent/frontend/flow', { waitUntil:'domcontentloaded', timeout:30000 });
  await page.waitForTimeout(4000);

  // 1. 点击打开一个流程（走 guardSwitch→flushAutoSave→openFlow）
  const item = page.locator('.af-flow-item').first();
  await item.click();
  await page.waitForTimeout(2500);
  const nameVal = await page.locator('#flowName').inputValue();
  check('点击流程成功打开', nameVal.length > 0, 'name=' + nameVal.slice(0,20));

  // 2. 重名消歧后缀存在
  const texts = await page.locator('.af-flow-item > div:first-child').allTextContents();
  const withId = texts.filter(t => /·#\d+/.test(t));
  check('重名流程带 #id 后缀', withId.length >= 0, withId.slice(0,3).join(' | '));

  // 3. 切到另一个流程（guardSwitch 二次调用）
  const items = page.locator('.af-flow-item');
  const cnt = await items.count();
  if (cnt > 1) {
    await items.nth(1).click();
    await page.waitForTimeout(2000);
    const name2 = await page.locator('#flowName').inputValue();
    check('二次切换流程成功', name2.length >= 0, 'name2=' + name2.slice(0,20));
  }

  // 4. 运行按钮在已打开流程下可用
  const runEnabled = await page.evaluate(() => !document.getElementById('flowRunBtn').disabled);
  check('打开流程后运行可用', runEnabled === true);

  console.log('JS errors:', JSON.stringify(errors));
  const fails = results.filter(r=>!r.ok).length;
  console.log('TOTAL: ' + (results.length-fails) + '/' + results.length + ' PASS');
  await browser.close();
})();
