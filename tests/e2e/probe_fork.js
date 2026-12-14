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

  // 打开 sid=1980（已知有 ≥2 条消息）
  const info = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    await new Promise(res => { app.openSession(1980); setTimeout(res, 2500); });
    const metas = [...document.querySelectorAll('.ac-msg-meta')].map(e => e.textContent.trim());
    const forkBtns = [...document.querySelectorAll('.ac-msg-assistant .ac-msg-acts .ac-act')].filter(b => b.textContent.includes('分叉')).length;
    const acts = document.querySelectorAll('.ac-msg-acts').length;
    return { sid: app.sessionId, metas, forkBtns, acts, msgCount: document.querySelectorAll('.ac-msg').length };
  });
  check('打开会话+消息数', info.sid === 1980 && info.msgCount >= 2, JSON.stringify({ sid: info.sid, msgs: info.msgCount }));
  check('meta 含时间戳', info.metas.some(m => /今天 \d{2}:\d{2}|\d{2}-\d{2} \d{2}:\d{2}/.test(m)), info.metas.join(' | '));
  check('分叉按钮渲染', info.forkBtns >= 1 && info.acts >= 2, 'fork=' + info.forkBtns + ' acts=' + info.acts);

  // 点击第一条 assistant 消息的分叉 → 新会话
  const forkRes = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    const btn = [...document.querySelectorAll('.ac-msg-assistant .ac-msg-acts .ac-act')].find(b => b.textContent.includes('分叉'));
    if (!btn) return { err: 'no-btn' };
    btn.click();
    await new Promise(r => setTimeout(r, 3500));
    return { newSid: app.sessionId, msgs: document.querySelectorAll('.ac-msg').length };
  });
  check('分叉生成新会话并切换', forkRes.newSid > 0 && forkRes.newSid !== 1980, JSON.stringify(forkRes));
  check('分叉会话消息数≤原会话', forkRes.msgs > 0 && forkRes.msgs <= info.msgCount, 'forked=' + forkRes.msgs + ' orig=' + info.msgCount);

  check('零 JS 错误', errors.length === 0, errors.slice(0, 3).join(';'));
  console.log('--- ' + results.filter(r => r.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(r => r.ok) ? 0 : 1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
