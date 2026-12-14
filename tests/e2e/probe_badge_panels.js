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

  // 1) 打开一个有标题的会话 → 顶栏徽标应显示「标题 · #id」
  const badge = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    await new Promise(res => { app.loadSessions(); setTimeout(res, 1200); });
    const sess = (app._sessions||[]).find(s => s.title);
    if (!sess) return { sess: false };
    await app.openSession(parseInt(sess.session_id, 10));
    await new Promise(r => setTimeout(r, 800));
    const b = document.getElementById('agentSessionBadge');
    return { sess: true, id: sess.session_id, title: sess.title, badge: b ? b.textContent : null, tip: b ? b.title : null };
  });
  check('徽标显示会话标题', !!(badge.badge && badge.badge.includes('#') && badge.title && badge.badge.includes(badge.title.slice(0,6))), JSON.stringify(badge));

  // 2) 协作面板：打开 → 外部点击关闭
  const collab = await page.evaluate(async () => {
    const panel = document.getElementById('agentCollabPanel');
    const btn = document.getElementById('agentCollabBtn');
    btn.click();
    await new Promise(r => setTimeout(r, 400));
    const opened = !panel.hidden;
    document.body.click(); // 外部点击
    await new Promise(r => setTimeout(r, 300));
    const closedByOutside = panel.hidden;
    // 再开 → 点任务按钮（互斥）→ 协作应关、任务应开
    btn.click();
    await new Promise(r => setTimeout(r, 300));
    document.getElementById('agentTasksBtn').click();
    await new Promise(r => setTimeout(r, 400));
    const tasksOpen = !document.getElementById('agentTasksPanel').hidden;
    const collabClosed = panel.hidden;
    return { opened, closedByOutside, tasksOpen, collabClosed };
  });
  check('协作面板外部点击关闭', collab.opened && collab.closedByOutside, JSON.stringify(collab));
  check('任务/协作面板互斥', collab.tasksOpen && collab.collabClosed, JSON.stringify(collab));

  check('零JS错误', errs.length === 0, errs.slice(0,3).join(';'));
  console.log('--- ' + results.filter(r=>r.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(r=>r.ok)?0:1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
