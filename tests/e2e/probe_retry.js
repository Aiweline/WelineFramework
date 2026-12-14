const { chromium } = require('playwright');
const results = [];
function check(name, ok, detail) { results.push({ name, ok: !!ok, detail: detail || '' }); console.log((ok ? 'PASS' : 'FAIL') + ' | ' + name + (detail ? ' | ' + detail : '')); }
const BASE = 'https://p05113ef3.test.weline.com';
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
  const errors = [];
  page.on('pageerror', e => errors.push('PAGEERROR: ' + e.message));
  await page.goto(BASE + '/agent/frontend/chat', { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp') || {}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(1500);

  const waitTurn = async (maxMs) => {
    const t0 = Date.now();
    while (Date.now() - t0 < maxMs) {
      const busy = await page.evaluate(() => { const a = document.getElementById('agentChatApp').__agentChatApp; return a && a.sending; });
      if (!busy && Date.now() - t0 > 3000) return true;
      await page.waitForTimeout(2000);
    }
    return false;
  };

  // 先确保有一问一答：打开 1980，若末条非 assistant 则补发一条
  const prep = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    await new Promise(res => { app.openSession(1980); setTimeout(res, 2500); });
    const msgs = [...document.querySelectorAll('.ac-msg')];
    const last = msgs[msgs.length - 1];
    return { count: msgs.length, lastIsAssistant: !!(last && last.classList.contains('ac-msg-assistant')) };
  });
  // 换稳定模型（ernie 免费档频繁 generation failed）
  await page.evaluate(() => {
    const sel = document.getElementById('agentModelSelect');
    if (sel && [...sel.options].some(o => o.value === 'auto/glm-5.3-flash')) { sel.value = 'auto/glm-5.3-flash'; sel.dispatchEvent(new Event('change')); }
  });
  await page.waitForTimeout(500);
  if (!prep.lastIsAssistant) {
    await page.locator('#agentInput').fill('请只回复「好」一个字，不要调用任何工具');
    await page.locator('#agentSend').click();
    check('补发建立问答对', await waitTurn(120000));
    await page.waitForTimeout(1500);
  }

  const pre = await page.evaluate(() => {
    const msgs = [...document.querySelectorAll('.ac-msg')];
    const last = msgs[msgs.length - 1];
    const retryBtn = last ? last.querySelector('.ac-act-retry') : null;
    return {
      msgCount: msgs.length,
      lastRole: last ? last.className : '',
      retryVisible: retryBtn ? getComputedStyle(retryBtn).display !== 'none' : false,
      actsCount: document.querySelectorAll('.ac-msg-acts').length,
    };
  });
  check('末条助手消息显示重新生成', pre.retryVisible === true && pre.msgCount >= 2, JSON.stringify(pre));

  await page.evaluate(() => {
    const last = [...document.querySelectorAll('.ac-msg')].pop();
    const btn = last && last.querySelector('.ac-act-retry');
    if (btn) btn.click();
  });
  check('重发回合完成', await waitTurn(150000));
  await page.waitForTimeout(1500);

  const post = await page.evaluate(() => {
    const msgs = [...document.querySelectorAll('.ac-msg')];
    const last = msgs[msgs.length - 1];
    return {
      count: msgs.length,
      lastIsAssistant: !!(last && last.classList.contains('ac-msg-assistant')),
      lastText: last ? (last.querySelector('.ac-md, .ac-bubble-user') || {}).textContent?.slice(0, 50) : '',
      userCount: msgs.filter(m => m.classList.contains('ac-msg-user')).length,
    };
  });
  check('重发后结构=一问一答且末条为助手回复', post.lastIsAssistant && post.userCount >= 1, JSON.stringify(post));

  // 服务端核对：末两条=新 user+assistant（旧 pair 已被 rewind 删除，不重复堆积）
  const srv = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    const r = await fetch('/agent/api/v1/chat/history?session_id=' + app.sessionId + '&limit=100');
    const j = await r.json();
    const list = (j.data && j.data.messages) || [];
    const tail = list.slice(-2).map(m => m.role).join(',');
    return { sid: app.sessionId, tail, count: list.length, assistants: list.filter(m => m.role === 'assistant').length };
  });
  check('服务端历史末两条=新一对', srv.tail === 'user,assistant' && srv.count <= 20, JSON.stringify(srv));

  check('零 JS 错误', errors.length === 0, errors.slice(0, 3).join(';'));
  console.log('--- ' + results.filter(r => r.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(r => r.ok) ? 0 : 1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
