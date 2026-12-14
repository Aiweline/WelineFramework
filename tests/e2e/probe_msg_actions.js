const { chromium } = require('playwright');
const results = [];
function check(name, ok, detail) { results.push({ name, ok: !!ok, detail: detail || '' }); console.log((ok ? 'PASS' : 'FAIL') + ' | ' + name + (detail ? ' | ' + detail : '')); }
const BASE = 'https://p05113ef3.test.weline.com';
(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, permissions: ['clipboard-read', 'clipboard-write'] });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push('PAGEERROR: ' + e.message));
  page.on('dialog', async d => { await d.dismiss(); }); // 回退确认一律取消，不删数据
  await page.goto(BASE + '/agent/frontend/chat', { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp') || {}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(2000);

  // 打开一个有历史的会话（优先 sid=1980 图片会话，否则取列表第一条）
  const opened = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    let sid = 0;
    try {
      const r = await fetch('/agent/api/v1/chat/history?session_id=1980&limit=50');
      const j = await r.json();
      if (j.success && (j.data.messages || []).length >= 2) sid = 1980;
    } catch (e) {}
    if (!sid) {
      const l = await fetch('/agent/api/v1/chat/sessions?channel=all&context_id=' + encodeURIComponent(localStorage.getItem('weline.agent.chat.context_id') || '') + '&limit=10').then(r => r.json());
      const list = (l.data && l.data.sessions) || [];
      for (const s of list) {
        const h = await fetch('/agent/api/v1/chat/history?session_id=' + s.session_id + '&limit=50').then(r => r.json());
        if (h.success && (h.data.messages || []).length >= 2) { sid = s.session_id; break; }
      }
    }
    if (!sid) return 0;
    await new Promise(res => { app.openSession(sid); setTimeout(res, 2500); });
    return sid;
  });
  check('打开历史会话', opened > 0, 'sid=' + opened);

  // 消息操作按钮
  const acts = await page.evaluate(() => {
    const out = { total: document.querySelectorAll('.ac-msg-acts').length, assistant: 0, user: 0, copy: 0, rewind: 0 };
    document.querySelectorAll('.ac-msg').forEach(m => {
      const btns = m.querySelectorAll('.ac-msg-acts .ac-act');
      if (!btns.length) return;
      const labels = [...btns].map(b => b.textContent.trim());
      if (m.classList.contains('ac-msg-assistant')) { out.assistant++; if (labels.includes('复制')) out.copy++; }
      if (m.classList.contains('ac-msg-user')) out.user++;
      if (labels.some(l => l.includes('回退'))) out.rewind++;
    });
    return out;
  });
  check('消息操作渲染(assistant复制+双方回退)', acts.total > 0 && acts.copy > 0 && acts.rewind === acts.total, JSON.stringify(acts));

  // 复制按钮真实写剪贴板
  const copyOk = await page.evaluate(async () => {
    const btn = [...document.querySelectorAll('.ac-msg-assistant .ac-msg-acts .ac-act')].find(b => b.textContent.trim() === '复制');
    if (!btn) return 'no-btn';
    btn.click();
    await new Promise(r => setTimeout(r, 400));
    try { return (await navigator.clipboard.readText()).length; } catch (e) { return 'clip-err:' + e.message; }
  });
  check('复制按钮写入剪贴板', typeof copyOk === 'number' && copyOk > 0, String(copyOk));

  // 回退按钮 → confirm 弹窗（dialog 已自动 dismiss，验证不删数据）
  const msgBefore = await page.locator('.ac-msg').count();
  await page.evaluate(() => {
    const btn = [...document.querySelectorAll('.ac-msg-acts .ac-act-danger')][0];
    if (btn) btn.click();
  });
  await page.waitForTimeout(800);
  const msgAfter = await page.locator('.ac-msg').count();
  check('回退需确认且取消不删数据', msgBefore === msgAfter, 'before=' + msgBefore + ' after=' + msgAfter);

  // 「回到底部」按钮
  const jump = await page.evaluate(async () => {
    const m = document.getElementById('agentMessages');
    const wrap = document.getElementById('agentJumpWrap');
    // 注入长内容保证可滚动
    const app = document.getElementById('agentChatApp').__agentChatApp;
    for (let i = 0; i < 20; i++) app.appendMessage('assistant', '填充 ' + i + ' ' + '长文。'.repeat(30));
    m.scrollTop = 0; m.dispatchEvent(new Event('scroll'));
    await new Promise(r => setTimeout(r, 300));
    const shownUp = !wrap.hidden;
    document.getElementById('agentJumpBottom').click();
    await new Promise(r => setTimeout(r, 300));
    const gap = m.scrollHeight - m.scrollTop - m.clientHeight;
    return { shownUp, hiddenAfter: wrap.hidden, gap };
  });
  check('回到底部按钮 显隐+点击到底', jump.shownUp && jump.hiddenAfter && jump.gap < 90, JSON.stringify(jump));

  check('零 JS 错误', errors.length === 0, errors.slice(0, 3).join(';'));
  console.log('--- ' + results.filter(r => r.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(r => r.ok) ? 0 : 1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
