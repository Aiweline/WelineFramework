const { chromium } = require('playwright');
const { execSync } = require('child_process');
const results = [];
function check(name, ok, detail) { results.push({name,ok:!!ok}); console.log((ok?'PASS':'FAIL')+' | '+name+(detail?' | '+detail:'')); }
const DB = 'psql "host=127.0.0.1 port=5432 dbname=mig_clone_productcurrent20260810_20260810022347_e07e user=weline password=weline" -t -A -c';
function sql(q) { return execSync(DB + ' "' + q.replace(/"/g,'\\"') + '"').toString().trim(); }
const SID = 1889, REQ = 'ta_probe_always_01';
function del() { sql(`DELETE FROM w_weline_agent_tool_approval WHERE req_id='${REQ}'`); }
(async () => {
  del();
  sql(`INSERT INTO w_weline_agent_tool_approval (req_id, session_id, skill_code, arguments, status, scope, created_at) VALUES ('${REQ}', ${SID}, 'filesystem.write', '{"path":"/tmp/y.txt"}', 'pending', 'once', ${Math.floor(Date.now()/1000)})`);
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext()).newPage();
  const errs = [];
  page.on('pageerror', e => errs.push(e.message));
  await page.goto('https://p05113ef3.test.weline.com/agent/frontend/chat', { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp')||{}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(1500);
  await page.evaluate(s => document.getElementById('agentChatApp').__agentChatApp.openSession(s), SID);
  await page.waitForTimeout(2500);
  // 点「始终允许」
  await page.locator('.ac-approval[data-req-id="' + REQ + '"] .ac-ap-always').click();
  await page.waitForTimeout(1500);
  const st = sql(`SELECT status FROM w_weline_agent_tool_approval WHERE req_id='${REQ}'`);
  check('始终允许→DB status=always', st === 'always', 'db=' + st);
  const card = await page.evaluate(req => {
    const c = document.querySelector('.ac-approval[data-req-id="' + req + '"]');
    return c ? { done: c.classList.contains('done'), label: (c.querySelector('.ac-approval-title')||{}).textContent||'' } : null;
  }, REQ);
  check('卡片结算「已始终允许」', card && card.done && /已始终允许/.test(card.label), JSON.stringify(card));
  // 注意：auto_approve_tools 由引擎在 approval_result=always 时写入——本探针无活回合，
  // 验证点到 status=always 为止；写库路径代码已审（AgentEngine:855-865）
  del();
  check('零JS错误', errs.length === 0, errs.slice(0,2).join(';'));
  console.log('--- ' + results.filter(x=>x.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(x=>x.ok)?0:1);
})().catch(e => { try{del();}catch(_){} console.log('FATAL', e); process.exit(1); });
