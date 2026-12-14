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
  const modelSel = page.locator('#agentModelSelect');
  const opts = await modelSel.locator('option').evaluateAll(els => els.map(e => ({ v: e.value, t: e.textContent.trim().slice(0, 40) })));
  console.log('model options:', JSON.stringify(opts.slice(0, 12)));
  const luna = opts.find(o => /luna/i.test(o.v + o.t));
  if (luna) { await modelSel.selectOption(luna.v); console.log('selected model =', luna.v); }
  await new Promise(r => setTimeout(r, 600));
  await page.locator('#agentInput').fill('【验收·repro2】请只回复 pong 两个字。');
  await page.locator('#agentInput').press('Enter');
  console.log('sent, waiting 50s...');
  for (let i = 0; i < 25; i++) {
    await new Promise(r => setTimeout(r, 2000));
    const last = await page.locator('#agentMessages .ac-msg').last().innerText().catch(() => '');
    if (/pong|失败|failed|error|密钥/i.test(last) && !/【验收/.test(last)) { console.log('REPLY:', last.slice(0, 200)); break; }
    if (/发送失败|Scope stamp/i.test(last)) { console.log('FAILMSG:', last.slice(0, 200)); break; }
  }
  await browser.close();
})().catch(e => { console.error('FATAL', e); process.exit(2); });
