/** 流程页其余画布模式实测：task角色对话 / dispatch派单 / optimize优化 / build AI生成 / flow运行 */
const { chromium } = require('playwright');
const BASE = 'https://p05113ef3.test.weline.com';
const PIERCE = 'w_fpc_pierce=288c9d0758522f62b8eb18fe4564d9497e3961aa32487d967fbe072e20de9c98';
const results = [];
function check(name, ok, detail) { results.push({name, ok:!!ok}); console.log((ok?'PASS':'FAIL')+' | '+name+(detail?' | '+String(detail).slice(0,140):'')); }
const sleep = ms => new Promise(r => setTimeout(r, ms));

async function openDrawer(page, btnSel) {
  await page.locator(btnSel).first().click();
  await sleep(2500);
  return page.locator('#afChat.open').count() + await page.locator('#afChat').evaluate(el => el.classList.contains('open') ? 1 : 0).catch(()=>0);
}
async function chatSend(page, text, waitMs) {
  const before = await page.locator('#afChatMsgs .af-chat-msg').count().catch(()=>0);
  await page.locator('#afChatInput').fill(text);
  await page.locator('#afChatInput').press('Enter');
  const t0 = Date.now();
  let lastTxt = '';
  while (Date.now() - t0 < waitMs) {
    await sleep(2000);
    const msgs = await page.locator('#afChatMsgs .af-chat-msg').allTextContents().catch(()=>[]);
    const tail = msgs.slice(before);
    if (tail.length) lastTxt = tail[tail.length-1];
    if (/失败|failed|error|不存在|未绑定|请先保存/i.test(lastTxt)) break;
    if (tail.length >= 2 && lastTxt.trim().length > 0) break; // user+assistant
  }
  const all = await page.locator('#afChatMsgs').innerText().catch(()=>'');
  return { lastTxt, fail: /发送失败|Scope stamp|ensure failed|派单失败|优化失败|请求失败/i.test(all) };
}

(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext({ viewport:{width:1440,height:900} })).newPage();
  page.on('pageerror', e => console.log('[pageerror]', e.message.slice(0,150)));
  await page.goto(BASE + '/agent/frontend/flow?' + PIERCE + '&flow_id=32', { waitUntil:'domcontentloaded', timeout:30000 });
  await page.waitForFunction(() => { const el=document.querySelector('[data-weline-load~="agentFlow"]'); return el && el.__agentFlowMounted===true; }, {timeout:20000}).catch(()=>{});
  await sleep(2500);
  // 确保节点展开
  if (await page.locator('.af-nodebox.is-open').count() === 0) {
    await page.locator('.af-nodebox .af-nodebox-head').first().click().catch(()=>{});
    await sleep(1200);
  }
  const nodeBtns = await page.locator('.af-nodebox .af-node-ops + .af-node-ai button, .af-node-ai button').evaluateAll(els=>els.map(e=>e.textContent.trim())).catch(()=>[]);
  console.log('  [info] 节点按钮:', JSON.stringify(nodeBtns));

  /* C1 角色对话 task 模式（真实会话 chat turn） */
  const taskBtn = page.locator('button', { hasText: '角色对话' }).first();
  if (await taskBtn.count()) {
    await taskBtn.click(); await sleep(2500);
    const mode = await page.locator('#afChatMode').innerText().catch(()=>'');
    check('C1 角色对话抽屉+模式', /角色|task/i.test(mode), mode);
    const r = await chatSend(page, '【验收·task】请只回复 pong 两个字。', 90000);
    check('C1 角色对话回复', /pong/i.test(r.lastTxt) && !r.fail, r.lastTxt.slice(0,80) + (r.fail?' [FAILTEXT]':''));
    await page.locator('#afChatClose').click().catch(()=>{}); await sleep(800);
  } else check('C1 角色对话按钮存在', false, 'no button');

  /* C2 派单 dispatch（一次性 node-task API） */
  const dispBtn = page.locator('button', { hasText: '派单' }).first();
  if (await dispBtn.count()) {
    await dispBtn.click(); await sleep(2000);
    const mode = await page.locator('#afChatMode').innerText().catch(()=>'');
    check('C2 派单抽屉+模式', /派单|dispatch/i.test(mode), mode);
    const r = await chatSend(page, '【验收·dispatch】这是验收派单，请回复收到即可。', 30000);
    check('C2 派单响应无失败', !r.fail, r.lastTxt.slice(0,80));
    await page.locator('#afChatClose').click().catch(()=>{}); await sleep(800);
  } else check('C2 派单按钮存在', false, 'no button');

  /* C3 优化提示词 optimize（一次性 node-optimize API） */
  const optBtn = page.locator('.af-ai-opt').first();
  if (await optBtn.count()) {
    await optBtn.click(); await sleep(2000);
    const mode = await page.locator('#afChatMode').innerText().catch(()=>'');
    check('C3 优化抽屉+模式', /优化|optimize/i.test(mode), mode);
    const r = await chatSend(page, '请把本节点提示词改成更简洁的版本', 60000);
    check('C3 优化响应无失败', !r.fail, r.lastTxt.slice(0,80));
    await page.locator('#afChatClose').click().catch(()=>{}); await sleep(800);
  } else check('C3 优化按钮存在', false, 'no button');

  /* C4 AI生成 build 模式（流程生成助手会话） */
  const aiBtn = page.locator('#flowAiBtn');
  if (await aiBtn.count()) {
    await page.locator('#afChatClose').click().catch(()=>{}); await sleep(800);
    await aiBtn.click({force:true}); await sleep(3000);
    const mode = await page.locator('#afChatMode').innerText().catch(()=>'');
    check('C4 AI生成抽屉+模式', /生成|build|助手/i.test(mode), mode);
    // 只验证会话建立+可输入，不强发（build 会改画布）
    const canType = await page.locator('#afChatInput').isEditable().catch(()=>false);
    check('C4 build 会话可输入', canType);
    await page.locator('#afChatClose').click().catch(()=>{});
    await sleep(500);
  } else check('C4 AI生成按钮存在', false, 'no #flowAiBtn');

  /* C5 运行流程：触发 runFlow，观察节点状态/日志事件流 */
  const runBtn = page.locator('#flowRunBtn');
  if (await runBtn.count()) {
    const disabled = await runBtn.isDisabled().catch(()=>true);
    if (!disabled) {
      const runInput = page.locator('.af-run textarea').first();
      if (await runInput.count()) { await runInput.fill('【验收】请只回复 pong 两个字。'); await sleep(400); }
      await runBtn.click();
      await sleep(3000);
      // 观察 40s 内是否出现运行态迹象（节点状态/日志行/运行chip）
      let sawRun = false, detail = '';
      for (let i=0;i<20;i++) {
        await sleep(2000);
        const st = await page.evaluate(() => {
          const statuses = [...document.querySelectorAll('.af-nodebox-status')].map(e=>e.textContent.trim());
          const logLines = document.querySelectorAll('.af-log-line, .lg-live, [class*="log"] .af-proc-line').length;
          const chips = [...document.querySelectorAll('.af-run-chip')].map(e=>e.textContent.trim().slice(0,30));
          return {statuses, logLines, chips};
        }).catch(()=>({statuses:[],logLines:0,chips:[]}));
        detail = JSON.stringify(st).slice(0,160);
        if (st.statuses.some(s=>/运行|进行|pending|running|queued/i.test(s)) || st.logLines>0 || st.chips.length) { sawRun=true; break; }
      }
      check('C5 流程运行已触发', sawRun, detail);
      // 尝试停止（如有停止按钮）避免后台空跑
      const stopBtn = page.locator('button', {hasText:/停止|取消/}).first();
      if (await stopBtn.count()) await stopBtn.click().catch(()=>{});
    } else check('C5 运行按钮可用', false, 'disabled');
  } else check('C5 运行按钮存在', false, 'no #flowRunBtn');

  console.log('\n==== ' + results.filter(r=>r.ok).length + ' PASS / ' + results.filter(r=>!r.ok).length + ' FAIL ====');
  results.forEach(r=>console.log((r.ok?'PASS':'FAIL')+'  '+r.name));
  await browser.close();
  process.exit(results.some(r=>!r.ok)?1:0);
})().catch(e=>{console.error('FATAL',e);process.exit(2);});
