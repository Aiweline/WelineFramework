const { chromium } = require('playwright');
const BASE = 'https://p05113ef3.test.weline.com';
const results = [];
function check(name, ok, detail) { results.push({name, ok: !!ok}); console.log((ok?'PASS':'FAIL')+' | '+name+(detail?' | '+detail:'')); }
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  const errors = [];
  page.on('pageerror', e => errors.push('PAGEERROR: ' + e.message));
  await page.goto(BASE + '/agent/frontend/flow', { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForTimeout(4000);
  // 打开 flow 32（点名字）
  await page.locator('.af-flow-item', { hasText: 'SEO优化流程' }).first().click();
  await page.waitForTimeout(2000);
  check('画布节点', await page.locator('.af-nodebox').count() === 3, 'nodes=' + await page.locator('.af-nodebox').count());
  // 展开第一个节点
  await page.locator('.af-nodebox').first().click();
  await page.waitForTimeout(1000);
  const aiBtns = await page.locator('.af-nodebox.is-open .af-node-ai button').allTextContents();
  check('AI按钮齐', aiBtns.length >= 4, aiBtns.join('/'));

  async function openDrawerAndSend(btnText, inputText, waitSec, tag) {
    const btn = page.locator('.af-nodebox.is-open .af-node-ai button', { hasText: btnText }).first();
    await btn.click();
    await page.waitForTimeout(1200);
    const open = await page.locator('#afChat.open').count() === 1;
    const mode = await page.locator('#afChatMode').textContent();
    check(tag + ' 抽屉打开', open, 'mode=' + mode);
    if (!open) return null;
    await page.locator('#afChatInput').fill(inputText);
    const before = await page.locator('#afChatMsgs .af-chat-msg').count();
    await page.locator('#afChatSend').click();
    // 等助手消息出现
    const deadline = Date.now() + waitSec * 1000;
    let ok = false, lastText = '';
    while (Date.now() < deadline) {
      await page.waitForTimeout(1500);
      const msgs = await page.locator('#afChatMsgs .af-chat-msg').allTextContents();
      const assistant = msgs.filter((t, i) => i >= before);
      const joined = assistant.join(' ');
      if (/任务已下达|已优化|优化后|【|失败|错误|收到/.test(joined) && assistant.length > 0) { ok = true; lastText = joined.slice(0, 120); break; }
      lastText = joined.slice(0, 120);
    }
    check(tag + ' 发送回执', ok, lastText || '(timeout)');
    return { mode, ok };
  }

  // 1. 派单
  const d = await openDrawerAndSend('派单', '只回复收到，不要执行任何操作', 60, '派单');
  // 2. 优化提示词（抽屉应重置消息）
  const o = await openDrawerAndSend('优化提示词', '语气更简洁，保留核心步骤', 90, '优化');
  // 回填验证：节点 textarea 应有内容
  if (o && o.ok) {
    await page.waitForTimeout(800);
    const taVal = await page.locator('.af-nodebox.is-open .af-field textarea').first().inputValue().catch(() => '');
    check('优化回填textarea', taVal.length > 50, 'len=' + taVal.length);
  }
  // 3. 角色对话（真实会话+流式）
  const t = await openDrawerAndSend('角色对话', '你好，请用一句话介绍你自己', 120, '角色对话');
  // 4. 节点助手
  const a = await openDrawerAndSend('节点助手', '这个节点当前的提示词主要做什么？一句话回答', 120, '节点助手');

  console.log('\nJS errors:', errors.length ? errors.slice(0, 8).join(' | ') : 'none');
  const fails = results.filter(r => !r.ok);
  console.log('SUMMARY: ' + (results.length - fails.length) + '/' + results.length);
  await browser.close();
})().catch(e => { console.log('FATAL', e.message); process.exit(1); });
