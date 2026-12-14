/**
 * 框架智能体 · 全链路实测探针（scope-bootstrap keyring 修复后）
 * 覆盖：主聊天页 发送/流式/Shift+Enter/@提及(queue)；流程页 节点助手 发送/流式
 * 运行：cd tests/e2e && node probe_agent_acceptance.js
 */
const { chromium } = require('playwright');
const BASE = 'https://p05113ef3.test.weline.com';
const PIERCE = 'w_fpc_pierce=288c9d0758522f62b8eb18fe4564d9497e3961aa32487d967fbe072e20de9c98';
const results = [];
function check(name, ok, detail) {
  results.push({ name, ok: !!ok, detail: detail || '' });
  console.log((ok ? 'PASS' : 'FAIL') + ' | ' + name + (detail ? ' | ' + String(detail).slice(0, 200) : ''));
}
const sleep = (ms) => new Promise(r => setTimeout(r, ms));

(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  const consoleErrs = [];
  const apiFails = [];
  page.on('pageerror', e => consoleErrs.push('PAGEERROR: ' + e.message));
  page.on('response', r => {
    const u = r.url();
    if (u.includes('/api/frontend/scope-bootstrap')) {
      console.log('  [scope-bootstrap]', r.status());
      if (r.status() >= 400) apiFails.push('scope-bootstrap ' + r.status());
    }
    if (u.includes('query-bin') && r.status() >= 400) apiFails.push('query-bin ' + r.status());
  });

  /* ================= A. 主聊天页 ================= */
  console.log('\n===== A. 主聊天页 /agent/frontend/chat =====');
  await page.goto(BASE + '/agent/frontend/chat?' + PIERCE, { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForSelector('#agentInput', { timeout: 20000 });
  await page.waitForFunction(() => {
    const el = document.querySelector('#agentChatApp');
    return el && el.__agentChatMounted === true;
  }, { timeout: 20000 }).catch(() => console.log('  [warn] agentChat mounted flag timeout'));
  await sleep(1500);

  const roleOpts = await page.locator('#agentRoleSelect option').allTextContents();
  check('A1 角色下拉已渲染', roleOpts.length > 1, roleOpts.join(','));
  const modelOpts = await page.locator('#agentModelSelect option').allTextContents();
  check('A1 模型下拉已渲染', modelOpts.length > 0, modelOpts.slice(0, 3).join(','));
  const projOpts = await page.locator('#agentProjectSelect option').allTextContents();
  check('A1 项目下拉已渲染', projOpts.length > 1, projOpts.join('|'));

  // 项目=验收项目 + 角色=总控（真实 glm 模型）
  const projSel = page.locator('#agentProjectSelect');
  const projVal = await projSel.locator('option', { hasText: '验收' }).first().getAttribute('value').catch(() => '1');
  await projSel.selectOption(projVal || '1');
  await sleep(700);
  const roleSel = page.locator('#agentRoleSelect');
  const roleTexts = await roleSel.locator('option').allTextContents();
  const roleIdx = roleTexts.findIndex(t => t.includes('总控'));
  if (roleIdx >= 0) await roleSel.selectOption({ index: roleIdx });
  await sleep(800);
  // 显式选一个已验证可用的模型（glm-5.3-flash magpie 通道），避免落到无 key 的供应商
  const modelSel = page.locator('#agentModelSelect');
  const modelVals = await modelSel.locator('option').evaluateAll(els => els.map(e => e.value)).catch(() => []);
  const goodModel = modelVals.find(v => /glm-5\.3-flash|ernie-5\.5/.test(v)) || modelVals[0] || '';
  if (goodModel) { await modelSel.selectOption(goodModel); await sleep(500); }
  console.log('  [info] probe model =', goodModel);

  // A2: Enter 发送 → 等 assistant 回复（真实模型 ~20-40s）
  const chatInput = page.locator('#agentInput');
  const userCountBefore = await page.locator('#agentMessages .ac-msg-user').count().catch(() => 0);
  await chatInput.fill('【验收·ping】请只回复 pong 两个字。');
  await chatInput.press('Enter');
  await sleep(2500);
  // 确认用户消息已上屏（Enter 发送生效）
  const userCountAfter = await page.locator('#agentMessages .ac-msg-user').count().catch(() => 0);
  check('A2 Enter 触发发送', userCountAfter > userCountBefore, 'before=' + userCountBefore + ' after=' + userCountAfter);
  let assistantText = '';
  for (let i = 0; i < 40; i++) {
    const nodes = await page.locator('#agentMessages .ac-msg-assistant').allTextContents().catch(() => []);
    const last = nodes.length ? nodes[nodes.length - 1] : '';
    if (last.trim().length > 0 && /pong/i.test(last)) { assistantText = last; break; }
    if (last.trim().length > 30) { assistantText = last; } // 非 pong 也记录
    await sleep(2000);
  }
  check('A2 助手回复出现', assistantText.length > 0, assistantText.slice(0, 120));
  check('A2 回复含 pong', /pong/i.test(assistantText), assistantText.slice(0, 80));
  const procCount = await page.locator('#agentMessages .ac-think, #agentMessages [class*="think"], #agentMessages [class*="proc"], #agentMessages [class*="tool"]').count().catch(() => 0);
  console.log('  [info] 过程元素数量=' + procCount);
  const failInChat = await page.locator('#agentMessages').innerText().catch(() => '');
  check('A2 无发送失败', !/发送失败|Scope stamp|ensure failed/i.test(failInChat), '');

  // A3: Shift+Enter 换行不发送
  const userBefore = await page.locator('#agentMessages .ac-msg-user').count().catch(() => 0);
  await chatInput.fill('');
  await chatInput.pressSequentially('第一行');
  await chatInput.press('Shift+Enter');
  await chatInput.pressSequentially('第二行');
  await sleep(400);
  const taVal = await chatInput.inputValue().catch(() => '');
  check('A3 Shift+Enter 换行', taVal.includes('\n'), JSON.stringify(taVal.slice(0, 40)));
  const userAfter = await page.locator('#agentMessages .ac-msg-user').count().catch(() => 0);
  check('A3 未误发送', userAfter === userBefore, 'before=' + userBefore + ' after=' + userAfter);
  await chatInput.fill('');

  // A4: @提及 queue 派单
  await chatInput.click();
  await chatInput.pressSequentially('@');
  await sleep(1500);
  const menuHidden = await page.locator('#agentMentionMenu').getAttribute('hidden').catch(() => 'x');
  const mentionVisible = !(menuHidden !== null && menuHidden !== undefined);
  check('A4 @弹层出现', mentionVisible);
  let mentionDone = false, mentionMode = '';
  for (let step = 0; step < 8 && !mentionDone; step++) {
    const items = page.locator('#agentMentionList [data-act]');
    const acts = await items.evaluateAll(els => els.map(e => ({ act: e.dataset.act, nid: e.dataset.nid, txt: (e.textContent || '').trim().slice(0, 30) }))).catch(() => []);
    console.log('  [mention step' + step + ']', JSON.stringify(acts.slice(0, 8)));
    if (acts.length === 0) break;
    // mode 步：找 data-act=mode
    const modeItem = acts.find(a => a.act === 'mode');
    if (modeItem) {
      const qIdx = acts.findIndex(a => a.act === 'mode' && /queue|排队/.test(a.txt));
      const pickIdx = qIdx >= 0 ? qIdx : acts.findIndex(a => a.act === 'mode');
      if (pickIdx >= 0) {
        await page.locator('#agentMentionList [data-act="mode"]').nth(pickIdx).click();
        mentionMode = acts[pickIdx].txt;
        mentionDone = true;
      }
      break;
    }
    // tree 步：优先展开项目/组织节点，再 pick 叶子
    const leafIdx = acts.findIndex(a => a.act === 'pick' || a.act === 'pickrole');
    const toggleIdx = acts.findIndex(a => a.act === 'toggle');
    // 优先点名字像角色/助手的叶子，否则先展开第一个 toggle
    let targetIdx = -1;
    for (let i = 0; i < acts.length; i++) {
      if ((acts[i].act === 'pick' || acts[i].act === 'pickrole') && /通用|助手|chat_agent|general|seo/i.test(acts[i].txt)) { targetIdx = i; break; }
    }
    if (targetIdx < 0 && leafIdx >= 0) targetIdx = leafIdx;
    if (targetIdx >= 0) {
      await items.nth(targetIdx).click();
    } else if (toggleIdx >= 0) {
      await items.nth(toggleIdx).click();
    } else {
      await items.first().click();
    }
    await sleep(1000);
  }
  await sleep(800);
  const chipCount = await page.locator('#agentMentionStrip > *').count().catch(() => 0);
  check('A4 提及 chip 出现', chipCount > 0, 'chips=' + chipCount + ' mode=' + mentionMode);
  if (chipCount > 0) {
    const asstBefore = await page.locator('#agentMessages .ac-msg-assistant').count().catch(() => 0);
    await chatInput.fill('【验收·queue】请只回复 pong 两个字。');
    await chatInput.press('Enter');
    await sleep(2500);
    const bodyText = await page.locator('body').innerText().catch(() => '');
    check('A4 派单消息无发送失败', !/发送失败|Scope stamp|ensure failed/i.test(bodyText), (bodyText.match(/发送失败[^\n]*/) || [''])[0]);
    // 等派单回流：新增 assistant 消息或任务状态变化（排除用户消息自身文本）
    let mentionReply = false, lastAsst = '';
    for (let i = 0; i < 30; i++) {
      const asst = await page.locator('#agentMessages .ac-msg-assistant').allTextContents().catch(() => []);
      const news = asst.slice(asstBefore);
      if (news.length) {
        lastAsst = news[news.length - 1];
        if (/pong|派单|团队|回复|已发送|排队|完成|结果/.test(lastAsst)) { mentionReply = true; break; }
      }
      await sleep(2000);
    }
    check('A4 派单回合有响应', mentionReply, lastAsst.slice(0, 100));
  }

  /* ================= B. 流程页 · 节点助手 ================= */
  console.log('\n===== B. 流程页 /agent/frontend/flow =====');
  await page.goto(BASE + '/agent/frontend/flow?' + PIERCE + '&flow_id=32', { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForFunction(() => {
    const el = document.querySelector('[data-weline-load~="agentFlow"]');
    return el && el.__agentFlowMounted === true;
  }, { timeout: 20000 }).catch(() => console.log('  [warn] agentFlow mounted flag timeout'));
  await sleep(2500);
  const flowItems = await page.locator('.af-flow-item').count();
  check('B1 流程列表渲染', flowItems > 0, 'items=' + flowItems);
  let nodeCount = await page.locator('.af-nodebox').count();
  if (nodeCount === 0) {
    await page.locator('.af-flow-item').first().click().catch(() => {});
    await sleep(2500);
    nodeCount = await page.locator('.af-nodebox').count();
  }
  check('B1 画布节点渲染(flow32)', nodeCount >= 1, 'nodes=' + nodeCount);

  // 节点默认收起：AI 操作按钮在展开的节点表单里，先展开第一个节点
  if (nodeCount > 0) {
    const expanded = await page.locator('.af-nodebox.is-open').count();
    if (expanded === 0) {
      await page.locator('.af-nodebox .af-nodebox-head').first().click().catch(() => {});
      await sleep(1200);
    }
  }
  const assistCount = await page.locator('.af-ai-assist').count();
  check('B2 节点助手按钮存在', assistCount > 0, 'count=' + assistCount);
  if (assistCount > 0) {
    await page.locator('.af-ai-assist').first().click();
    await sleep(3000);
    const chatOpen = await page.locator('#afChat.open').count();
    check('B2 助手抽屉打开', chatOpen > 0);
    const modeLabel = await page.locator('#afChatMode').innerText().catch(() => '');
    check('B2 模式=节点助手', /节点助手|assist/i.test(modeLabel), modeLabel);

    const fInput = page.locator('#afChatInput');
    const fSend = page.locator('#afChatSend');
    await fInput.fill('【验收·assist】请只回复 pong 两个字。');
    await fSend.click();
    await sleep(2000);
    let fAssistant = '', fProc = 0, fThink = 0;
    for (let i = 0; i < 40; i++) {
      const msgs = await page.locator('#afChatMsgs .af-chat-msg.assistant').allTextContents().catch(() => []);
      const last = msgs.length ? msgs[msgs.length - 1] : '';
      fProc = await page.locator('#afChatMsgs .af-proc-line').count().catch(() => 0);
      fThink = await page.locator('#afChatMsgs .af-chat-thinking').count().catch(() => 0);
      if (last.trim().length > 0 && /pong/i.test(last)) { fAssistant = last; break; }
      if (last.trim().length > 30) fAssistant = last;
      await sleep(2000);
    }
    check('B3 节点助手回复出现', fAssistant.length > 0, fAssistant.slice(0, 120));
    check('B3 回复含 pong', /pong/i.test(fAssistant), fAssistant.slice(0, 80));
    console.log('  [info] proc行=' + fProc + ' thinking块=' + fThink);
    const failText = await page.locator('#afChatMsgs').innerText().catch(() => '');
    check('B3 无发送失败', !/发送失败|Scope stamp|ensure failed/i.test(failText), failText.slice(0, 100));
  }

  /* ================= 汇总 ================= */
  console.log('\n===== 汇总 =====');
  const pass = results.filter(r => r.ok).length;
  const fail = results.filter(r => !r.ok).length;
  results.forEach(r => console.log((r.ok ? 'PASS' : 'FAIL') + '  ' + r.name + (r.detail ? '  -- ' + String(r.detail).slice(0, 100) : '')));
  console.log('\nscope-bootstrap failures: ' + (apiFails.length ? apiFails.join('; ') : 'none'));
  console.log('pageerrors: ' + (consoleErrs.length ? consoleErrs.slice(0, 5).join(' | ') : 'none'));
  console.log(`\n==== PASS=${pass} FAIL=${fail} ====`);
  await browser.close();
  process.exit(fail > 0 ? 1 : 0);
})().catch(e => { console.error('PROBE FATAL', e); process.exit(2); });
