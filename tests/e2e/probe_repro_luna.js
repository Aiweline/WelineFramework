const { chromium } = require('playwright');
const BASE = 'https://p05113ef3.test.weline.com';
const PIERCE = 'w_fpc_pierce=288c9d0758522f62b8eb18fe4564d9497e3961aa32487d967fbe072e20de9c98';
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
  page.on('pageerror', e => console.log('[pageerror]', e.message.slice(0, 200)));
  await page.goto(BASE + '/agent/frontend/chat?' + PIERCE, { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForSelector('#agentInput', { timeout: 20000 });
  await new Promise(r => setTimeout(r, 2500));
  // 选角色=总控（默认模型 gpt-6-luna）
  const roleSel = page.locator('#agentRoleSelect');
  const texts = await roleSel.locator('option').allTextContents();
  const idx = texts.findIndex(t => t.includes('总控'));
  if (idx >= 0) { await roleSel.selectOption({ index: idx }); await new Promise(r => setTimeout(r, 800)); }
  const modelVal = await page.locator('#agentModelSelect').inputValue().catch(() => '');
  console.log('model selected =', modelVal);
  await page.locator('#agentInput').fill('【验收·repro】请只回复 pong 两个字。');
  await page.locator('#agentInput').press('Enter');
  console.log('sent, waiting 45s...');
  for (let i = 0; i < 22; i++) {
    await new Promise(r => setTimeout(r, 2000));
    const last = await page.locator('#agentMessages .ac-msg').last().innerText().catch(() => '');
    if (/pong|失败|failed|error/i.test(last) && !/【验收/.test(last)) { console.log('REPLY:', last.slice(0, 150)); break; }
    if (/发送失败|Scope stamp/i.test(last)) { console.log('FAILMSG:', last.slice(0, 150)); break; }
  }
  await browser.close();
})().catch(e => { console.error('FATAL', e); process.exit(2); });
