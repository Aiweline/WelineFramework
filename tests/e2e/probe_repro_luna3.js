const { chromium } = require('playwright');
const BASE = 'https://p05113ef3.test.weline.com';
const PIERCE = 'w_fpc_pierce=288c9d0758522f62b8eb18fe4564d9497e3961aa32487d967fbe072e20de9c98';
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
  page.on('console', m => { const t = m.text(); if (/BinQuery|Weline|error|fail/i.test(t)) console.log('  [c.' + m.type() + ']', t.replace(/\x1b\[[0-9;]*m/g, '').slice(0, 160)); });
  page.on('pageerror', e => console.log('[pageerror]', e.message.slice(0, 200)));
  page.on('request', r => { const u = r.url(); if (u.includes('query-bin') || u.includes('/api/framework/stream')) console.log('  >>', r.method(), u.slice(0, 110)); });
  page.on('response', r => { const u = r.url(); if (u.includes('query-bin') || u.includes('/api/framework/stream')) console.log('  <<', r.status(), u.slice(0, 110)); });
  await page.goto(BASE + '/agent/frontend/chat?' + PIERCE, { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForSelector('#agentInput', { timeout: 20000 });
  await new Promise(r => setTimeout(r, 4000));
  const modelSel = page.locator('#agentModelSelect');
  await modelSel.selectOption('gpt-6-luna');
  await new Promise(r => setTimeout(r, 1200));
  console.log('modelCode now =', await page.evaluate(() => { try { return document.querySelector('#agentModelSelect').value; } catch(e){ return '?'; } }));
  await page.locator('#agentInput').fill('【验收·repro3】请只回复 pong 两个字。');
  await page.locator('#agentInput').press('Enter');
  console.log('--- sent, watching 60s ---');
  for (let i = 0; i < 30; i++) {
    await new Promise(r => setTimeout(r, 2000));
    const info = await page.evaluate(() => {
      const msgs = [...document.querySelectorAll('#agentMessages .ac-msg')];
      const last = msgs.length ? msgs[msgs.length-1].innerText.slice(0,120) : '';
      const ta = document.querySelector('#agentInput');
      return { n: msgs.length, last, inputVal: ta ? ta.value.slice(0,30) : null, sendDisabled: document.querySelector('#agentSend') ? document.querySelector('#agentSend').disabled : null };
    }).catch(e => ({ err: e.message }));
    console.log('  [t+' + ((i+1)*2) + 's]', JSON.stringify(info).slice(0, 220));
    if (info.last && /pong|失败|failed|error|密钥|generation/i.test(info.last) && !/【验收/.test(info.last)) break;
  }
  await browser.close();
})().catch(e => { console.error('FATAL', e); process.exit(2); });
