const { chromium } = require('playwright');
const { execSync } = require('child_process');
const results = [];
function check(name, ok, detail) { results.push({name,ok:!!ok}); console.log((ok?'PASS':'FAIL')+' | '+name+(detail?' | '+detail:'')); }
const DB = 'psql "host=127.0.0.1 port=5432 dbname=mig_clone_productcurrent20260810_20260810022347_e07e user=weline password=weline" -t -A -c';
function sql(q) { return execSync(DB + ' "' + q.replace(/"/g,'\\"') + '"').toString().trim(); }
function setAct(sid, status, atOffset) {
  const at = Math.floor(Date.now()/1000) + (atOffset||0);
  sql(`UPDATE w_weline_agent_chat_session SET metadata = (metadata::jsonb || '{"activity_status":"${status}","activity_at":${at},"confirmed_at":0}'::jsonb)::text WHERE session_id=${sid}`);
}
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext()).newPage();
  const errs = [];
  page.on('pageerror', e => errs.push(e.message));
  await page.goto('https://p05113ef3.test.weline.com/agent/frontend/chat', { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp')||{}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(2000);

  const sid = await page.evaluate(() => {
    const n = document.querySelector('.ac-session[data-session-id]');
    return n ? parseInt(n.dataset.sessionId, 10) : 0;
  });
  check('取到渲染中会话', sid > 0, 'sid=' + sid);
  if (!sid) { process.exit(1); }

  const origMeta = sql(`SELECT metadata FROM w_weline_agent_chat_session WHERE session_id=${sid}`);
  const dotOf = () => page.evaluate((s) => {
    const n = document.querySelector('.ac-session[data-session-id="' + s + '"] .ac-session-dot');
    return n ? { cls: n.className, tip: n.title } : 'NO_ITEM';
  }, sid);
  const refresh = () => page.evaluate(() => document.getElementById('agentChatApp').__agentChatApp.refreshSessionDots());

  try {
    // 1. running（新鲜 activity_at）→ 绿点「在工作」
    setAct(sid, 'running', 0);
    await refresh(); await page.waitForTimeout(1200);
    const d1 = await dotOf();
    check('running→绿点在工作', typeof d1==='object' && /\brunning\b/.test(d1.cls) && d1.tip==='在工作', JSON.stringify(d1));

    // 2. failed（新鲜）→ 黄点「异常」
    setAct(sid, 'failed', 0);
    await refresh(); await page.waitForTimeout(1200);
    const d2 = await dotOf();
    check('failed→黄点异常', typeof d2==='object' && /\berror\b/.test(d2.cls) && d2.tip==='异常', JSON.stringify(d2));

    // 3. running 但 activity_at 超 300s → 疑似中断→黄点
    setAct(sid, 'running', -400);
    await refresh(); await page.waitForTimeout(1200);
    const d3 = await dotOf();
    check('stale running→黄点异常', typeof d3==='object' && /\berror\b/.test(d3.cls), JSON.stringify(d3));

    // 4. done（新鲜、未确认）→ 蓝点「工作完成（待确认）」
    setAct(sid, 'done', 0);
    await refresh(); await page.waitForTimeout(1200);
    const d4 = await dotOf();
    check('done→蓝点待确认', typeof d4==='object' && /\bdone\b/.test(d4.cls) && d4.tip==='工作完成（待确认）', JSON.stringify(d4));
  } finally {
    // 恢复原始 metadata
    sql(`UPDATE w_weline_agent_chat_session SET metadata = '${origMeta.replace(/'/g,"''")}' WHERE session_id=${sid}`);
    await refresh(); await page.waitForTimeout(1200);
  }
  const d5 = await dotOf();
  check('恢复后色点还原', typeof d5==='object' && /confirmed|done|error/.test(d5.cls), JSON.stringify(d5));
  check('零JS错误', errs.length === 0, errs.slice(0,2).join(';'));
  console.log('--- ' + results.filter(x=>x.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(x=>x.ok)?0:1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
