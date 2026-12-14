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

  // 0) 状态机单元验证：_turnVisible 矩阵
  const unit = await page.evaluate(() => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    const out = {};
    // 已有会话回合：origin=100
    app._turnOriginSid = 100; app._turnSid = 0;
    app.sessionId = 100; out.existing_same = app._turnVisible();
    app.sessionId = 200; out.existing_other = app._turnVisible();
    app.sessionId = 0;   out.existing_newchat = app._turnVisible();
    // 新会话回合：origin=0，未解析
    app._turnOriginSid = 0; app._turnSid = 0;
    app.sessionId = 0;   out.new_pre_newchat = app._turnVisible();
    app.sessionId = 200; out.new_pre_other = app._turnVisible();
    // 新会话回合：已解析 turnSid=300
    app._turnSid = 300;
    app.sessionId = 300; out.new_post_same = app._turnVisible();
    app.sessionId = 200; out.new_post_other = app._turnVisible();
    app.sessionId = 0;   out.new_post_newchat = app._turnVisible();
    // 复位
    app._turnOriginSid = 0; app._turnSid = 0; app.sessionId = 0;
    return out;
  });
  const unitOk = unit.existing_same===true && unit.existing_other===false && unit.existing_newchat===false
    && unit.new_pre_newchat===true && unit.new_pre_other===false
    && unit.new_post_same===true && unit.new_post_other===false && unit.new_post_newchat===false;
  check('_turnVisible 状态机矩阵', unitOk, JSON.stringify(unit));

  // 1) 打开 1989 发送，~150ms 后切到 1984（抢在流式事件窗口内）
  const r1 = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    await app.openSession(1989);
    await new Promise(r => setTimeout(r, 600));
    const before = document.querySelectorAll('.ac-msg').length;
    const ta = document.querySelector('textarea');
    ta.value = '回合中切换会话验收2：请只回复 好';
    ta.dispatchEvent(new Event('input', { bubbles: true }));
    await new Promise(r => setTimeout(r, 150));
    app.send();
    return { before, sending: app.sending, sid: app.sessionId };
  });
  check('会话1989发送回合', r1.sending === true, JSON.stringify(r1));

  // 立即切换（不等流式——agent_info 等事件随后到达）
  const r2 = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    await app.openSession(1984);
    await new Promise(r => setTimeout(r, 300));
    return { sid: app.sessionId, msgs: document.querySelectorAll('.ac-msg').length,
             events: document.querySelectorAll('.ac-event').length };
  });
  check('切换后停留1984', r2.sid === 1984, JSON.stringify(r2));

  // 回合结束前后多次采样 1984 DOM 计数——应始终稳定
  const samples = [];
  for (let i = 0; i < 20; i++) {
    const s = await page.evaluate(() => {
      const app = document.getElementById('agentChatApp').__agentChatApp;
      return { sending: app.sending, sid: app.sessionId,
               msgs: document.querySelectorAll('.ac-msg').length,
               events: document.querySelectorAll('.ac-event').length };
    });
    samples.push(s);
    if (!s.sending && i > 2) break;
    await page.waitForTimeout(500);
  }
  const last = samples[samples.length - 1];
  const stable = samples.every(s => s.msgs === r2.msgs && s.events === r2.events && s.sid === 1984);
  check('回合期间1984 DOM零污染+会话不被抢回', stable && last.sending === false,
        'samples=' + samples.length + ' msgs=' + r2.msgs + '->' + last.msgs + ' sid=' + last.sid);

  // 1989 重开：用户消息已落库
  const r4 = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    await app.openSession(1989);
    await new Promise(r => setTimeout(r, 600));
    const titles = [...document.querySelectorAll('.ac-msg')].map(m => (m.textContent||'').slice(0,30));
    return { msgs: document.querySelectorAll('.ac-msg').length, hasNew: titles.some(t => t.includes('回合中切换会话验收2')) };
  });
  check('1989用户消息已落库', r4.hasNew === true, 'msgs=' + r4.msgs);

  check('零JS错误', errs.length === 0, errs.slice(0,3).join(';'));
  console.log('--- ' + results.filter(r=>r.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(r=>r.ok)?0:1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
