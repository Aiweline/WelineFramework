const { chromium } = require('playwright');
const BASE = 'https://p05113ef3.test.weline.com';
const results = [];
function check(name, ok, detail) { results.push({name, ok:!!ok}); console.log((ok?'PASS':'FAIL')+' | '+name+(detail?' | '+detail:'')); }
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext({ viewport:{width:1440,height:900} })).newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));

  // === 流程页 ===
  await page.goto(BASE + '/agent/frontend/flow', { waitUntil:'domcontentloaded', timeout:30000 });
  await page.waitForTimeout(4000);

  // 1. 空画布（未选流程）运行按钮应禁用
  const runDisabledEmpty = await page.evaluate(() => document.getElementById('flowRunBtn').disabled);
  check('空画布运行按钮禁用', runDisabledEmpty === true);

  // 2. 流程列表无重复副本
  const names = await page.locator('.af-flow-item > div:first-child').allTextContents();
  const dup = names.filter((n,i)=>names.indexOf(n)!==i);
  check('流程列表无重名', dup.length===0, dup.length?('dups:'+JSON.stringify([...new Set(dup)])):'');

  // 3. 新建流程→加节点→运行按钮恢复可用
  await page.locator('#flowNewBtn').click();
  await page.waitForTimeout(800);
  await page.locator('.af-add-fab').first().click();
  await page.waitForTimeout(1200);
  const runEnabledWithNode = await page.evaluate(() => !document.getElementById('flowRunBtn').disabled);
  check('有节点后运行按钮可用', runEnabledWithNode === true);

  // === 聊天页 ===
  await page.goto(BASE + '/agent/frontend/chat', { waitUntil:'domcontentloaded', timeout:30000 });
  await page.waitForTimeout(4000);

  // 4. 空输入发送键禁用
  const sendDisabledEmpty = await page.evaluate(() => document.getElementById('agentSend').disabled);
  check('空输入发送键禁用', sendDisabledEmpty === true);

  // 5. 输入后发送键可用，清空后再次禁用
  await page.locator('#agentInput').fill('测试');
  await page.waitForTimeout(300);
  const sendEnabledTyped = await page.evaluate(() => !document.getElementById('agentSend').disabled);
  check('输入后发送键可用', sendEnabledTyped === true);
  await page.locator('#agentInput').fill('');
  await page.waitForTimeout(300);
  const sendDisabledCleared = await page.evaluate(() => document.getElementById('agentSend').disabled);
  check('清空后发送键禁用', sendDisabledCleared === true);

  // 6. 占位文案已改
  const ph = await page.locator('#agentInput').getAttribute('placeholder');
  check('占位文案=Enter发送', /Enter 发送|Enter to send/.test(ph||''), ph);

  console.log('JS errors:', JSON.stringify(errors));
  const fails = results.filter(r=>!r.ok).length;
  console.log('TOTAL: ' + (results.length-fails) + '/' + results.length + ' PASS');
  await browser.close();
})();
