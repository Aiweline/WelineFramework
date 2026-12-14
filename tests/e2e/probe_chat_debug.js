const { chromium } = require('playwright');
const BASE = 'https://p05113ef3.test.weline.com';
const PIERCE = 'w_fpc_pierce=288c9d0758522f62b8eb18fe4564d9497e3961aa32487d967fbe072e20de9c98';
(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  page.on('console', m => { const t = m.text(); if (/error|fail|Weline|scope|worker|stream|task/i.test(t)) console.log('  [console.' + m.type() + ']', t.slice(0, 200)); });
  page.on('pageerror', e => console.log('  [pageerror]', e.message.slice(0, 300)));
  page.on('request', r => { const u = r.url(); if (u.includes('/api/') || u.includes('query-bin') || u.includes('stream') || u.includes('worker')) console.log('  >> REQ', r.method(), u.slice(0, 140)); });
  page.on('response', r => { const u = r.url(); if (u.includes('/api/') || u.includes('query-bin') || u.includes('stream')) console.log('  << RES', r.status(), u.slice(0, 140)); });
  page.on('requestfailed', r => console.log('  !! FAIL', r.url().slice(0, 120), r.failure() && r.failure().errorText));

  await page.goto(BASE + '/agent/frontend/chat?' + PIERCE, { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForSelector('#agentInput', { timeout: 20000 });
  await new Promise(r => setTimeout(r, 4000));
  console.log('--- sending message ---');
  await page.locator('#agentInput').fill('【验收·ping】请只回复 pong 两个字。');
  await page.locator('#agentInput').press('Enter');
  for (let i = 0; i < 30; i++) {
    await new Promise(r => setTimeout(r, 2000));
    const msgs = await page.locator('#agentMessages .ac-msg').evaluateAll(els => els.map(e => e.className + ' :: ' + (e.textContent || '').slice(0, 80))).catch(() => []);
    const last = msgs[msgs.length - 1] || '';
    console.log('  [t+' + (i * 2 + 2) + 's]', 'msgs=' + msgs.length, '| last:', last.slice(0, 120));
    if (/pong/i.test(last)) break;
    if (/发送失败|Scope stamp|ensure failed/i.test(last)) break;
  }
  // dump runtime task handle state if exposed
  const dbg = await page.evaluate(() => {
    try {
      const app = window.__agentChatApp || null;
      return { hasApp: !!app, sessionId: app && app.sessionId, taskHandle: app && app.taskHandle, sending: app && app.sending };
    } catch (e) { return { err: e.message }; }
  }).catch(e => ({ evalErr: e.message }));
  console.log('  [debug]', JSON.stringify(dbg));
  await browser.close();
})().catch(e => { console.error('FATAL', e); process.exit(2); });
