const { chromium } = require('playwright');
const results = [];
function check(name, ok, detail) { results.push({name,ok:!!ok}); console.log((ok?'PASS':'FAIL')+' | '+name+(detail?' | '+detail:'')); }
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext()).newPage();
  const errs = [];
  page.on('pageerror', e => errs.push(e.message));
  await page.goto('https://p05113ef3.test.weline.com/agent/frontend/chat', { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(document.getElementById('agentChatApp')||{}).__agentChatApp, { timeout: 20000 });
  await page.waitForTimeout(1200);

  // ---- A. _friendlyTurnError 单元映射 ----
  const map = await page.evaluate(() => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    const f = app._friendlyTurnError.bind(app);
    return {
      genfail: f('generation failed'),
      quota: f('HTTP 429: quota exceeded, usage limit reached'),
      key: f('401 Unauthorized: invalid api key'),
      timeout: f('Request timeout after 30000ms'),
      ctx: f('context length exceeded: maximum context window'),
      tool: f('The required tool call could not be completed with the current role skills or permissions.'),
      empty: f(''),
      unknown: f('some weird backend error xyz'),
    };
  });
  check('generation failed→友好提示', /模型未返回有效内容/.test(map.genfail) && !/generation failed/.test(map.genfail), map.genfail.slice(0,50));
  check('429/quota→配额提示', /配额|限流/.test(map.quota), map.quota.slice(0,40));
  check('401→密钥提示', /密钥|API/.test(map.key), map.key.slice(0,40));
  check('timeout→超时提示', /超时/.test(map.timeout), map.timeout.slice(0,40));
  check('ctx length→长度提示', /长度限制/.test(map.ctx), map.ctx.slice(0,40));
  check('tool fail→工具提示', /工具调用/.test(map.tool), map.tool.slice(0,40));
  check('空串→兜底提示', /模型未返回有效内容/.test(map.empty), map.empty.slice(0,40));
  check('未知错误→生成失败前缀', /^生成失败：/.test(map.unknown), map.unknown.slice(0,40));

  // ---- B. refreshSessionDots：后台回合色点 ----
  // 打开会话 2020（有内容的活跃会话），发一条消息，3s 后切走并手动刷新色点
  await page.evaluate(() => { document.getElementById('agentChatApp').__agentChatApp.openSession(2020); });
  await page.waitForTimeout(2500);
  const dotBefore = await page.evaluate(() => {
    const n = document.querySelector('.ac-session[data-session-id="2020"] .ac-session-dot');
    return n ? n.className : 'NO_ITEM';
  });
  await page.locator('#agentInput').fill('请写一段约200字的产品说明，分点列出。');
  await page.locator('#agentSend').click();
  await page.waitForTimeout(3500); // 等服务端 markTurnActivity(running)
  // 切到另一个会话（回合在后台继续）
  await page.evaluate(() => { document.getElementById('agentChatApp').__agentChatApp.openSession(1989); });
  await page.waitForTimeout(800);
  // 手动触发静默刷新（等价于 20s 轮询命中）
  await page.evaluate(() => { document.getElementById('agentChatApp').__agentChatApp.refreshSessionDots(); });
  await page.waitForTimeout(1500);
  const dotDuring = await page.evaluate(() => {
    const n = document.querySelector('.ac-session[data-session-id="2020"] .ac-session-dot');
    return n ? { cls: n.className, tip: n.title } : 'NO_ITEM';
  });
  check('后台回合会话出现 running 色点', typeof dotDuring === 'object' && /running/.test(dotDuring.cls), JSON.stringify({before:dotBefore, during:dotDuring}));
  // 等回合结束 → 再刷新，色点应脱离 running
  const t0 = Date.now();
  while (Date.now() - t0 < 120000) {
    const busy = await page.evaluate(() => document.getElementById('agentChatApp').__agentChatApp.sending);
    if (!busy && Date.now() - t0 > 3000) break;
    await page.waitForTimeout(2000);
  }
  await page.evaluate(() => { document.getElementById('agentChatApp').__agentChatApp.refreshSessionDots(); });
  await page.waitForTimeout(1200);
  const dotAfter = await page.evaluate(() => {
    const n = document.querySelector('.ac-session[data-session-id="2020"] .ac-session-dot');
    return n ? n.className : 'NO_ITEM';
  });
  check('回合结束色点脱离 running', typeof dotAfter === 'string' && !/running/.test(dotAfter), dotAfter);
  check('refreshSessionDots 定时器已注册', await page.evaluate(() => !!document.getElementById('agentChatApp').__agentChatApp._dotTimer));
  check('零JS错误', errs.length === 0, errs.slice(0,2).join(';'));
  console.log('--- ' + results.filter(x=>x.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(x=>x.ok)?0:1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
