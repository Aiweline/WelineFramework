const { chromium } = require('playwright');
const results = [];
function check(name, ok, detail) { results.push({name,ok:!!ok}); console.log((ok?'PASS':'FAIL')+' | '+name+(detail?' | '+detail:'')); }
const BASE = 'https://p05113ef3.test.weline.com';
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext()).newPage();
  const errs = [];
  page.on('pageerror', e => errs.push(e.message));
  page.on('dialog', d => d.accept());
  await page.goto(BASE + '/agent/frontend/chat', { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp')||{}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(1500);

  // 新会话 + 发送消息（生成成败不影响用户消息落库与标题派生）
  const send = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    app.newChat();
    await new Promise(r => setTimeout(r, 500));
    const ta = document.querySelector('.ac-input textarea, #agentChatInput, textarea');
    if (!ta) return { ta: false };
    ta.value = '自动标题验收：测试会话命名功能是否生效';
    ta.dispatchEvent(new Event('input', { bubbles: true }));
    await new Promise(r => setTimeout(r, 200));
    app.send();
    return { ta: true, sid: app.sessionId };
  });
  check('发送消息', !!send.ta, JSON.stringify(send));
  await page.waitForTimeout(6000); // 用户消息落库 + 回合进行中即可

  // 会话列表里找最新会话标题
  const title = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    await new Promise(res => { app.loadSessions(); setTimeout(res, 1500); });
    // 新会话通常排最前或按 context 分组；直接查 _sessions 里 title 非空的最新一条
    const list = (app._sessions || []).filter(s => s.title && s.title !== '');
    const newest = list.sort((a,b) => (b.session_id||0)-(a.session_id||0))[0];
    return { newest: newest ? { id: newest.session_id, title: newest.title } : null, titled: list.length, total: (app._sessions||[]).length };
  });
  check('新会话自动获得标题', !!(title.newest && title.newest.title.includes('自动标题验收')), JSON.stringify(title));

  check('零JS错误', errs.length === 0, errs.slice(0,3).join(';'));
  console.log('--- ' + results.filter(r=>r.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(r=>r.ok)?0:1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
