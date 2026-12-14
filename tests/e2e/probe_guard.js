const { chromium } = require('playwright');
const { execSync } = require('child_process');
const results = [];
function check(name, ok, detail) { results.push({name,ok:!!ok}); console.log((ok?'PASS':'FAIL')+' | '+name+(detail?' | '+detail:'')); }
const DB = 'psql "host=127.0.0.1 port=5432 dbname=mig_clone_productcurrent20260810_20260810022347_e07e user=weline password=weline" -t -A -c';
function sql(q) { return execSync(DB + ' "' + q.replace(/"/g,'\\"') + '"').toString().trim(); }
const SID = 1889;
const origMeta = sql(`SELECT metadata FROM w_weline_agent_chat_session WHERE session_id=${SID}`);
function setAct(status, atOffset) {
  const at = Math.floor(Date.now()/1000) + (atOffset||0);
  sql(`UPDATE w_weline_agent_chat_session SET metadata = (metadata::jsonb || '{"activity_status":"${status}","activity_at":${at}}'::jsonb)::text WHERE session_id=${SID}`);
}
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext()).newPage();
  const errs = [];
  page.on('pageerror', e => errs.push(e.message));
  await page.goto('https://p05113ef3.test.weline.com/agent/frontend/chat', { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp')||{}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(1500);
  await page.evaluate((sid) => document.getElementById('agentChatApp').__agentChatApp.openSession(sid), SID);
  await page.waitForTimeout(2000);

  const refreshDots = () => page.evaluate(() => {
    document.getElementById('agentChatApp').__agentChatApp.refreshSessionDots();
  });
  try {
    // 1. 活回合（running+新鲜）→ 发送被拒，显示「正在处理中」
    setAct('running', 0);
    await refreshDots(); await page.waitForTimeout(1200);
    await page.locator('#agentInput').fill('并发护栏测试-应被拦截');
    await page.locator('#agentSend').click();
    await page.waitForTimeout(3500);
    const blocked = await page.evaluate(() => {
      const msgs = Array.from(document.querySelectorAll('.ac-msg, .ac-message, [class*=msg]')).map(n => n.textContent || '');
      return msgs.some(t => t.includes('正在处理中')) || document.body.textContent.includes('正在处理中');
    });
    check('活回合发送被拦截提示', blocked);
    const actAfter = sql(`SELECT metadata::jsonb->>'activity_status' FROM w_weline_agent_chat_session WHERE session_id=${SID}`);
    check('拦截后未产生新回合（仍running）', actAfter === 'running', 'act=' + actAfter);

    // 2. 疑似中断（running+stale 400s）→ 放行（发出真实回合，不要求成功只要求不被护栏拦）
    setAct('running', -400);
    await refreshDots(); await page.waitForTimeout(1200);
    const busyBefore = await page.evaluate(() => (document.body.textContent.match(/正在处理中/g) || []).length);
    await page.locator('#agentInput').fill('stale running 放行测试 ping');
    await page.locator('#agentSend').click();
    await page.waitForTimeout(4000);
    const busyAfter = await page.evaluate(() => (document.body.textContent.match(/正在处理中/g) || []).length);
    const notBlocked = busyAfter === busyBefore; // 计数不增=没有新拦截提示（旧提示仍在 DOM）
    check('stale回合放行不拦截', notBlocked, 'before=' + busyBefore + ' after=' + busyAfter);
    // 等回合收尾（成败均可，护栏已验证）
    const t0 = Date.now();
    while (Date.now() - t0 < 60000) {
      const busy = await page.evaluate(() => document.getElementById('agentChatApp').__agentChatApp.sending);
      if (!busy) break;
      await page.waitForTimeout(2000);
    }
  } finally {
    sql(`UPDATE w_weline_agent_chat_session SET metadata = '${origMeta.replace(/'/g,"''")}' WHERE session_id=${SID}`);
  }
  check('零JS错误', errs.length === 0, errs.slice(0,2).join(';'));
  console.log('--- ' + results.filter(x=>x.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(x=>x.ok)?0:1);
})().catch(e => { try { sql(`UPDATE w_weline_agent_chat_session SET metadata = '${origMeta.replace(/'/g,"''")}' WHERE session_id=${SID}`); } catch(_){} console.log('FATAL', e); process.exit(1); });
