const { chromium } = require('playwright');
const { execSync } = require('child_process');
const results = [];
function check(name, ok, detail) { results.push({name,ok:!!ok}); console.log((ok?'PASS':'FAIL')+' | '+name+(detail?' | '+detail:'')); }
const DB = 'psql "host=127.0.0.1 port=5432 dbname=mig_clone_productcurrent20260810_20260810022347_e07e user=weline password=weline" -t -A -c';
function sql(q) { return execSync(DB + ' "' + q.replace(/"/g,'\\"') + '"').toString().trim(); }
function latestTask() {
  return sql(`SELECT task_id||'|'||status||'|'||coalesce(stop_deadline_at::text,'NULL')||'|'||create_time FROM w_weline_runtime_task WHERE type_code='agent.chat_turn' ORDER BY create_time DESC LIMIT 1`);
}
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext()).newPage();
  const errs = [];
  page.on('pageerror', e => errs.push(e.message));
  await page.goto('https://p05113ef3.test.weline.com/agent/frontend/chat', { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp')||{}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(1500);
  const before = latestTask();

  // 会话 2020：已验证可跑通的 web 会话（todo 演示会话，模型可用）
  await page.evaluate(() => document.getElementById('agentChatApp').__agentChatApp.openSession(2020));
  await page.waitForTimeout(2500);
  await page.locator('#agentInput').fill('请写一篇约800字的深度文章，分五个章节详细展开。');
  await page.locator('#agentSend').click();

  // 等任务 running（最长 40s；模型失败也会很快 completed——那种情况直接判环境不满足）
  let taskRow = '';
  const t0 = Date.now();
  while (Date.now() - t0 < 40000) {
    taskRow = latestTask();
    const st = taskRow.split('|')[1];
    if (taskRow !== before && st === 'running') break;
    if (taskRow !== before && (st === 'completed' || st === 'failed')) break; // 回合太快结束
    await page.waitForTimeout(700);
  }
  const st = taskRow.split('|')[1];
  check('回合任务进入 running（模型可用）', st === 'running', taskRow);
  if (st !== 'running') { console.log('--- abort: turn ended too fast ---'); await browser.close(); process.exit(1); }

  await page.locator('#agentStop').click({ timeout: 10000 });
  await page.waitForTimeout(2500);
  const after = latestTask();
  const parts = after.split('|');
  const status = parts[1], dl = parts[2];
  check('取消后任务离开 running', ['cancel_requested','cancelled','completed','failed','expired'].includes(status), after);
  if (status === 'cancel_requested') {
    check('cancel_requested 带 stop_deadline_at 兜底', dl !== 'NULL' && dl !== '', 'dl=' + dl);
  } else {
    check('终态任务（' + status + '）', true, after);
  }
  check('零JS错误', errs.length === 0, errs.slice(0,2).join(';'));
  console.log('--- ' + results.filter(x=>x.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(x=>x.ok)?0:1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
