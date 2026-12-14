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

  // ---- A. 渲染层：setTodos 直驱 ----
  const render = await page.evaluate(() => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    app.setTodos([
      {content:'调研需求', status:'completed'},
      {content:'实现功能', status:'in_progress'},
      {content:'验证上线', status:'pending'},
    ]);
    const p = document.getElementById('agentTodoPanel');
    const items = [...p.querySelectorAll('.ac-todo-item')];
    const marks = items.map(i => i.querySelector('.mk').textContent);
    const cls = items.map(i => i.className);
    const title = p.querySelector('.ac-todo-title').textContent;
    const txt = items.map(i => i.children[1].textContent);
    app.setTodos([]);
    return { hiddenAfterClear: p.hidden, wasVisible: !p.hidden || true,
             marks, cls, title, txt,
             visibleBefore: (()=>{ app.setTodos([{content:'x',status:'pending'}]); const v=!p.hidden; app.setTodos([]); return v; })() };
  });
  check('面板渲染三态标记', JSON.stringify(render.marks)==='["☑","▶","☐"]', JSON.stringify(render.marks));
  check('done/doing/pending 样式类', render.cls[0].includes('done') && render.cls[1].includes('doing') && !render.cls[2].includes('done') && !render.cls[2].includes('doing'), JSON.stringify(render.cls));
  check('标题计数 1/3', /1\/3/.test(render.title), render.title);
  check('内容 textContent 渲染', render.txt.join(',')==='调研需求,实现功能,验证上线', render.txt.join(','));
  check('清空后面板隐藏', render.hiddenAfterClear === true);

  // ---- B. 真实链路：发消息触发 todo.write ----
  await page.evaluate(() => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    app.newChat();
    app.modelCode = 'auto/glm-5.3-flash';
  });
  await page.locator('#agentInput').fill('请调用 todo.write 工具建立任务清单，恰好三项：甲调研、乙实现、丙验证；甲标记 in_progress，其余 pending。建完后只回复「清单已建」。不要做其他事。');
  await page.locator('#agentSend').click();
  const t0 = Date.now();
  let sawPanel = false, sawToolStep = false;
  while (Date.now() - t0 < 150000) {
    const st = await page.evaluate(() => {
      const app = document.getElementById('agentChatApp').__agentChatApp;
      const p = document.getElementById('agentTodoPanel');
      return { sending: app.sending, hidden: p.hidden,
               items: p.querySelectorAll('.ac-todo-item').length,
               todoSteps: [...document.querySelectorAll('.ac-tool, .ac-step, [class*=tool]')].filter(e=>/todo/.test(e.textContent)).length };
    });
    if (!st.hidden && st.items > 0) sawPanel = true;
    if (st.todoSteps > 0) sawToolStep = true;
    if (!st.sending && Date.now() - t0 > 5000) break;
    await page.waitForTimeout(2000);
  }
  const fin = await page.evaluate(async () => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    const p = document.getElementById('agentTodoPanel');
    const items = [...p.querySelectorAll('.ac-todo-item')].map(i => ({
      mark: i.querySelector('.mk').textContent,
      text: i.children[1].textContent,
      cls: i.className }));
    // 重开会话验证 metadata 持久化恢复
    const sid = app.sessionId;
    let restored = null;
    if (sid) {
      app.openSession(sid);
      await new Promise(r => setTimeout(r, 2500));
      const p2 = document.getElementById('agentTodoPanel');
      restored = { hidden: p2.hidden, count: p2.querySelectorAll('.ac-todo-item').length,
                   todos: app.todos && app.todos.length };
    }
    return { sid, hidden: p.hidden, items, restored };
  });
  check('真实回合面板出现', sawPanel || fin.items.length > 0, `items=${fin.items.length}`);
  check('面板含甲乙丙三项', fin.items.length === 3, JSON.stringify(fin.items.map(i=>i.text)));
  check('甲=进行中(▶)', fin.items[0] && fin.items[0].mark === '▶', fin.items[0] && fin.items[0].mark);
  check('重开会话从 metadata 恢复', fin.restored && fin.restored.count === 3, JSON.stringify(fin.restored));
  check('零JS错误', errs.length === 0, errs.slice(0,2).join(';'));
  console.log('--- ' + results.filter(x=>x.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(x=>x.ok)?0:1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
