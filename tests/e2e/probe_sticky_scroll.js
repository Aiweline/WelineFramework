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
  await page.waitForTimeout(5000);

  // 注入足够消息制造滚动条（不发 AI）
  await page.evaluate(() => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    app.newChat();
    for (let i = 0; i < 30; i++) {
      app.appendMessage('user', '用户消息 ' + i + ' ' + '填充内容让滚动条出现。'.repeat(3));
      app.appendMessage('assistant', '助手回复 ' + i + ' ' + '更多内容。'.repeat(5));
    }
  });
  await page.waitForTimeout(400);

  const canScroll = await page.evaluate(() => {
    const m = document.getElementById('agentMessages');
    return m.scrollHeight > m.clientHeight + 100;
  });
  check('消息区可滚动', canScroll);

  // 1. 滚到顶部 → stick=false；追加消息不应拽回底部
  await page.evaluate(() => { const m = document.getElementById('agentMessages'); m.scrollTop = 0; m.dispatchEvent(new Event('scroll')); });
  await page.waitForTimeout(200);
  const r1 = await page.evaluate(() => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    const m = document.getElementById('agentMessages');
    const before = m.scrollTop;
    app.appendMessage('assistant', '流式追加一');
    app.appendEvent('tool', { text: '工具事件' });
    return { stick: app._stickBottom, before, after: m.scrollTop, moved: Math.abs(m.scrollTop - before) };
  });
  check('上翻时追加不拽底', r1.stick === false && r1.moved < 30, JSON.stringify(r1));

  // 2. 滚到底部 → stick=true；追加应跟随到底
  await page.evaluate(() => { const m = document.getElementById('agentMessages'); m.scrollTop = m.scrollHeight; m.dispatchEvent(new Event('scroll')); });
  await page.waitForTimeout(200);
  const r2 = await page.evaluate(() => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    const m = document.getElementById('agentMessages');
    app.appendMessage('assistant', '底部追加');
    return { stick: app._stickBottom, gap: m.scrollHeight - m.scrollTop - m.clientHeight };
  });
  check('贴底时追加跟随', r2.stick === true && r2.gap < 90, JSON.stringify(r2));

  // 3. openSession 强制到底（显式导航不受 stick 影响）
  await page.evaluate(() => { const m = document.getElementById('agentMessages'); m.scrollTop = 0; m.dispatchEvent(new Event('scroll')); });
  const r3 = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    const list = await fetch('/agent/api/v1/chat/sessions?channel=all&context_id=' + encodeURIComponent(localStorage.getItem('weline.agent.chat.context_id') || '') + '&limit=5').then(r => r.json());
    const sid = ((list.data && list.data.sessions) || [])[0] && ((list.data.sessions)[0].session_id);
    if (!sid) return { skip: true };
    await new Promise(res => { app.openSession(sid); setTimeout(res, 2500); });
    const m = document.getElementById('agentMessages');
    return { gap: m.scrollHeight - m.scrollTop - m.clientHeight, stick: app._stickBottom };
  });
  check('打开会话强制到底', r3.skip || r3.gap < 90, JSON.stringify(r3));

  check('零 JS 错误', errors.length === 0, errors.slice(0, 3).join(';'));
  console.log('--- ' + results.filter(r => r.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(r => r.ok) ? 0 : 1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
