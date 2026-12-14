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
  await page.evaluate(() => { document.getElementById('agentChatApp').__agentChatApp.openSession(1980); });
  await page.waitForTimeout(2500);
  const r = await page.evaluate(() => {
    // 找到带 message_id=7655 的消息气泡
    const wraps = [...document.querySelectorAll('.ac-msg')];
    const target = wraps.find(w => w.dataset.messageId === '7655');
    if (!target) return { found: false, acts: document.querySelectorAll('.ac-msg-acts').length };
    const acts = [...target.querySelectorAll('.ac-act')].map(b => b.textContent.trim());
    const cont = [...target.querySelectorAll('.ac-act')].find(b => b.textContent.includes('继续'));
    return { found: true, acts, hasContinue: !!cont, contTitle: cont ? cont.title : '' };
  });
  check('标记消息渲染「继续」按钮', r.found && r.hasContinue, JSON.stringify(r));
  check('操作条含复制/分叉/重试/回退', r.found && ['复制','⑂ 分叉','重新生成','↩ 回退到此处'].every(x => r.acts.includes(x)), JSON.stringify(r.acts));
  check('零JS错误', errs.length === 0, errs.slice(0,2).join(';'));
  console.log('--- ' + results.filter(x=>x.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(x=>x.ok)?0:1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
