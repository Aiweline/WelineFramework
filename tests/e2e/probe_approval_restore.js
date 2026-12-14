const { chromium } = require('playwright');
const { execSync } = require('child_process');
const results = [];
function check(name, ok, detail) { results.push({name,ok:!!ok}); console.log((ok?'PASS':'FAIL')+' | '+name+(detail?' | '+detail:'')); }
const DB = 'psql "host=127.0.0.1 port=5432 dbname=mig_clone_productcurrent20260810_20260810022347_e07e user=weline password=weline" -t -A -c';
function sql(q) { return execSync(DB + ' "' + q.replace(/"/g,'\\"') + '"').toString().trim(); }
const SID = 1889, REQ = 'ta_probe_restore_01';
function insApproval(reqId, status) {
  sql(`INSERT INTO w_weline_agent_tool_approval (req_id, session_id, skill_code, arguments, status, scope, created_at) VALUES ('${reqId}', ${SID}, 'filesystem.write', '{"path":"/tmp/x.txt","content":"hi"}', '${status}', 'once', ${Math.floor(Date.now()/1000)})`);
}
function delApproval(reqId) { sql(`DELETE FROM w_weline_agent_tool_approval WHERE req_id='${reqId}'`); }
function apStatus(reqId) { return sql(`SELECT status FROM w_weline_agent_tool_approval WHERE req_id='${reqId}'`); }
(async () => {
  delApproval(REQ); // 预清理
  insApproval(REQ, 'pending');
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext()).newPage();
  const errs = [];
  page.on('pageerror', e => errs.push(e.message));
  await page.goto('https://p05113ef3.test.weline.com/agent/frontend/chat', { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp')||{}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(1500);
  await page.evaluate((sid) => document.getElementById('agentChatApp').__agentChatApp.openSession(sid), SID);
  await page.waitForTimeout(2500);

  // 1. 打开会话 → pending 审批卡自动补回
  const card = await page.evaluate((req) => {
    const c = document.querySelector('.ac-approval[data-req-id="' + req + '"]');
    if (!c) return null;
    return {
      skill: (c.querySelector('code')||{}).textContent || '',
      args: (c.querySelector('.ac-approval-args')||{}).textContent || '',
      btns: Array.from(c.querySelectorAll('.ac-approval-actions button')).map(b => b.textContent),
      done: c.classList.contains('done'),
    };
  }, REQ);
  check('历史补回审批卡渲染', !!card, JSON.stringify(card && {skill:card.skill, btns:card.btns}));
  check('卡片含 skill_code+参数+三按钮', card && card.skill==='filesystem.write' && card.args.includes('x.txt') && card.btns.length===3, card && card.args.slice(0,60));

  // 2. 点「允许」→ DB 状态翻转 + 卡片本地结算
  await page.locator('.ac-approval[data-req-id="' + REQ + '"] .ac-ap-ok').click();
  await page.waitForTimeout(1500);
  const st1 = apStatus(REQ);
  const card2 = await page.evaluate((req) => {
    const c = document.querySelector('.ac-approval[data-req-id="' + req + '"]');
    return c ? { done: c.classList.contains('done'), label: (c.querySelector('.ac-approval-title')||{}).textContent || '' } : null;
  }, REQ);
  check('批准写入 DB status=approved', st1 === 'approved', 'db=' + st1);
  check('卡片本地结算为已允许', card2 && card2.done && /已允许/.test(card2.label), JSON.stringify(card2));

  // 3. 再造一条 pending → 整页 reload → openSession 仍能补回（刷新不丢）
  const REQ2 = 'ta_probe_restore_02';
  delApproval(REQ2); insApproval(REQ2, 'pending');
  await page.reload({ waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp')||{}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(1500);
  await page.evaluate((sid) => document.getElementById('agentChatApp').__agentChatApp.openSession(sid), SID);
  await page.waitForTimeout(2500);
  const card3 = await page.evaluate((req) => !!document.querySelector('.ac-approval[data-req-id="' + req + '"]'), REQ2);
  check('刷新页面后 pending 审批仍补回', card3 === true);

  delApproval(REQ); delApproval(REQ2);
  check('零JS错误', errs.length === 0, errs.slice(0,2).join(';'));
  console.log('--- ' + results.filter(x=>x.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(x=>x.ok)?0:1);
})().catch(e => { delApproval(REQ); try{delApproval('ta_probe_restore_02');}catch(_){} console.log('FATAL', e); process.exit(1); });
