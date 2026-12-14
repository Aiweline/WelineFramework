const { chromium } = require('playwright');
const results = [];
function check(name, ok, detail) { results.push({name,ok:!!ok}); console.log((ok?'PASS':'FAIL')+' | '+name+(detail?' | '+detail:'')); }
const BASE = 'https://p05113ef3.test.weline.com';

async function filterTo(page, q) {
  await page.evaluate(async (query) => {
    const f = document.getElementById('agentSessionFilter');
    if (f) { f.value = query; f.dispatchEvent(new Event('input', { bubbles: true })); }
    await new Promise(r => setTimeout(r, 800));
  }, q);
}

(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext()).newPage();
  const errs = [];
  page.on('pageerror', e => errs.push(e.message));
  page.on('dialog', d => d.accept());
  await page.goto(BASE + '/agent/frontend/chat', { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp')||{}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(1500);

  // 筛选定位会话 1989（筛选命中强制展开不截断）
  await filterTo(page, '1989');
  const menu = await page.evaluate(async () => {
    const item = document.querySelector('.ac-session[data-session-id="1989"]');
    if (!item) return { item: false };
    item.querySelector('.ac-session-ops').click();
    await new Promise(r => setTimeout(r, 400));
    const menu = document.getElementById('agentSessionOpsMenu');
    const labels = menu ? [...menu.querySelectorAll('.ac-popup-item')].map(b => b.textContent.trim()) : [];
    return { item: true, labels };
  });
  check('ops菜单含重命名+删除', !!(menu.labels && menu.labels.some(l=>l.includes('重命名')) && menu.labels.some(l=>l.includes('删除'))), JSON.stringify(menu.labels));

  // 行内重命名：点「重命名」→ input 出现 → 输入 → Enter
  const ren = await page.evaluate(async () => {
    const menu = document.getElementById('agentSessionOpsMenu');
    if (!menu) return { menu: false };
    const btn = [...menu.querySelectorAll('.ac-popup-item')].find(b => b.textContent.includes('重命名'));
    if (!btn) return { clicked: false };
    btn.click();
    await new Promise(r => setTimeout(r, 400));
    const item = document.querySelector('.ac-session[data-session-id="1989"]');
    const input = item ? item.querySelector('.ac-session-rename') : null;
    if (!input) return { clicked: true, input: false };
    input.value = 'UI改名验证';
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    await new Promise(r => setTimeout(r, 1500));
    // 重新筛选确保列表刷新后标题可见
    const f = document.getElementById('agentSessionFilter');
    if (f) { f.value = '1989'; f.dispatchEvent(new Event('input', { bubbles: true })); }
    await new Promise(r => setTimeout(r, 800));
    const after = document.querySelector('.ac-session[data-session-id="1989"] .ac-session-title');
    return { clicked: true, input: true, title: after ? after.textContent : null };
  });
  check('行内重命名提交生效', ren.title === 'UI改名验证', JSON.stringify(ren));

  // 删除：归档视图筛选定位 1961
  await page.evaluate(async () => {
    const tog = document.getElementById('agentArchivedToggle');
    if (tog && !tog.classList.contains('on')) tog.click();
    await new Promise(r => setTimeout(r, 1500));
  });
  await filterTo(page, '1961');
  const del = await page.evaluate(async () => {
    const item = document.querySelector('.ac-session[data-session-id="1961"]');
    if (!item) return { found: false };
    item.querySelector('.ac-session-ops').click();
    await new Promise(r => setTimeout(r, 300));
    const menu = document.getElementById('agentSessionOpsMenu');
    const btn = menu ? [...menu.querySelectorAll('.ac-popup-item')].find(b => b.textContent.includes('删除')) : null;
    if (!btn) return { found: true, btn: false };
    btn.click();
    await new Promise(r => setTimeout(r, 1800));
    const gone = !document.querySelector('.ac-session[data-session-id="1961"]');
    return { found: true, btn: true, gone };
  });
  check('归档会话删除生效', del.gone === true, JSON.stringify(del));

  check('零JS错误', errs.length === 0, errs.slice(0,3).join(';'));
  console.log('--- ' + results.filter(r=>r.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(r=>r.ok)?0:1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
