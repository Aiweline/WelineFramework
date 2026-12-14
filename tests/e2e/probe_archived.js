const { chromium } = require('playwright');
const fs = require('fs');
const BASE = 'https://p05113ef3.test.weline.com';
const SECRET = fs.readFileSync('generated/framework/fpc_pierce_secret', 'utf8').trim();
const Q = 'w_fpc_pierce=' + SECRET;
const out = {};
const errors = [];
(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  page.on('pageerror', e => errors.push('PAGEERROR: ' + e.message));
  await page.goto(BASE + '/agent/frontend/chat', { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForTimeout(6000);

  out.toggleExists = await page.$('#agentArchivedToggle') !== null;
  const itemCount = await page.locator('#agentSessionList .ac-session').count();
  out.activeItems = itemCount;

  // 拿一个真实 sid（优先点第一个会话项）
  const sid = await page.evaluate(() => {
    const n = document.querySelector('#agentSessionList .ac-session[data-session-id]');
    return n ? parseInt(n.dataset.sessionId, 10) : 0;
  });
  out.sid = sid;

  // API 闭环：archive → archived 列表 → unarchive → active 恢复
  const api = await page.evaluate(async ({ sid, sec }) => {
    const q = 'w_fpc_pierce=' + sec;
    const ctxId = localStorage.getItem('weline.agent.chat.context_id') || '';
    const post = (p, b) => fetch('/agent/api/v1/chat/' + p, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify(b) }).then(r => r.json());
    const get = (p) => fetch('/agent/api/v1/chat/' + p).then(r => r.json());
    const res = {};
    res.archive = await post('archive', { session_id: sid });
    const archList = await get('sessions?channel=all&context_id=' + encodeURIComponent(ctxId) + '&limit=100&status=archived');
    res.archTotal = ((archList.data && archList.data.sessions) || []).length;
    res.inArchived = ((archList.data && archList.data.sessions) || []).some(s => s.session_id === sid);
    res.unarchive = await post('unarchive', { session_id: sid });
    const actList = await get('sessions?channel=all&context_id=' + encodeURIComponent(ctxId) + '&limit=100');
    res.backInActive = ((actList.data && actList.data.sessions) || []).some(s => s.session_id === sid);
    return res;
  }, { sid, sec: SECRET });
  out.api = api;

  // UI：点「已归档」→ 归档视图渲染
  await page.click('#agentArchivedToggle');
  await page.waitForTimeout(1500);
  out.archViewItems = await page.locator('#agentSessionList .ac-session').count();
  out.archBadges = await page.locator('#agentSessionList .ac-session-arch').count();
  out.toggleOn = await page.evaluate(() => document.querySelector('#agentArchivedToggle').classList.contains('on'));

  // 归档视图里第一个会话的 ops 菜单应含「取消归档」
  if (out.archViewItems > 0) {
    out.opsLabels = await page.evaluate(async () => {
      const btn = document.querySelector('#agentSessionList .ac-session .ac-session-ops');
      if (!btn) return 'no-btn';
      btn.click();
      await new Promise(r => setTimeout(r, 300));
      const menu = document.getElementById('agentSessionOpsMenu');
      const labels = menu ? [...menu.querySelectorAll('.ac-popup-item')].map(b => b.textContent.trim()) : [];
      return labels.join('|');
    });
    await page.keyboard.press('Escape');
    await page.mouse.click(700, 400);
    await page.waitForTimeout(300);
  }

  // 切回 active 视图
  await page.click('#agentArchivedToggle');
  await page.waitForTimeout(1200);
  out.backItems = await page.locator('#agentSessionList .ac-session').count();
  out.jsErrors = errors;
  console.log(JSON.stringify(out, null, 1));
  await browser.close();
})().catch(e => { console.log(JSON.stringify({ ...out, fatal: String(e), jsErrors: errors }, null, 1)); process.exit(1); });
