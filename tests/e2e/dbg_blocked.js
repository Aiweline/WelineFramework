const { chromium } = require('playwright');
const { execSync } = require('child_process');
const DB = 'psql "host=127.0.0.1 port=5432 dbname=mig_clone_productcurrent20260810_20260810022347_e07e user=weline password=weline" -t -A -c';
const sql = q => execSync(DB + ' "' + q.replace(/"/g,'\\"') + '"').toString().trim();
const SID = 1889;
const orig = sql(`SELECT metadata FROM w_weline_agent_chat_session WHERE session_id=${SID}`);
(async () => {
  const at = Math.floor(Date.now()/1000);
  sql(`UPDATE w_weline_agent_chat_session SET metadata = (metadata::jsonb || '{"activity_status":"running","activity_at":${at}}'::jsonb)::text WHERE session_id=${SID}`);
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext()).newPage();
  page.on('console', m => { if (m.type()==='error') console.log('CONSOLE-ERR', m.text().slice(0,150)); });
  await page.goto('https://p05113ef3.test.weline.com/agent/frontend/chat', { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp')||{}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(1500);
  await page.evaluate(s => document.getElementById('agentChatApp').__agentChatApp.openSession(s), SID);
  await page.waitForTimeout(2000);
  await page.locator('#agentInput').fill('dbg blocked send');
  await page.locator('#agentSend').click();
  await page.waitForTimeout(6000);
  const tail = await page.evaluate(() => {
    const col = document.querySelector('#agentChatApp .ac-col, #agentChatApp [class*=col]') || document.body;
    return Array.from(col.querySelectorAll('div')).slice(-8).map(n => (n.className||'') + ' :: ' + (n.textContent||'').slice(0,120));
  });
  console.log(tail.join('\n---\n'));
  await browser.close();
  sql(`UPDATE w_weline_agent_chat_session SET metadata = '${orig.replace(/'/g,"''")}' WHERE session_id=${SID}`);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
