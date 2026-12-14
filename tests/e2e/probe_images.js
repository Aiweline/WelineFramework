const { chromium } = require('playwright');
const results = [];
function check(name, ok, detail) { results.push({ name, ok: !!ok, detail: detail || '' }); console.log((ok ? 'PASS' : 'FAIL') + ' | ' + name + (detail ? ' | ' + detail : '')); }
const BASE = 'https://p05113ef3.test.weline.com';
const PNG_DATAURL = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAAXNSR0IArs4c6QAAAARnQU1BAACxjwv8YQUAAAAJcEhZcwAADsMAAA7DAcdvqGQAAAATSURBVBhXY/iPA4YMmBEjRv4nKkYI/zEoMDAwMDAAAP//AwBdJH9o4fL9xQAAAABJRU5ErkJggg==';
(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
  const errors = [];
  page.on('pageerror', e => errors.push('PAGEERROR: ' + e.message));
  await page.goto(BASE + '/agent/frontend/chat', { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForTimeout(5000);

  const appOk = await page.evaluate(() => !!(document.getElementById('agentChatApp') || {}).__agentChatApp);
  check('app 挂载', appOk);

  // A. appendMessage 用户图（渲染路径，不发 AI）
  const a = await page.evaluate((du) => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    app.newChat();
    app.appendMessage('user', '看图', { images: [{ name: 'probe.png', url: du }] });
    const imgs = document.querySelectorAll('.ac-msg .ac-msg-imgs .ac-msg-img');
    return { count: imgs.length, src: imgs[0] ? imgs[0].src.slice(0, 30) : '' };
  }, PNG_DATAURL);
  check('用户气泡图片缩略图', a.count === 1, JSON.stringify(a));

  // B. markdown 图片（assistant）
  const b = await page.evaluate((du) => {
    const app = document.getElementById('agentChatApp').__agentChatApp;
    app.appendMessage('assistant', '前文 ![示意图](' + du + ') 后文');
    const imgs = document.querySelectorAll('.ac-md-img');
    return { count: imgs.length, alt: imgs[0] ? imgs[0].alt : '' };
  }, PNG_DATAURL);
  check('markdown ![]() 渲染为 img', b.count === 1 && b.alt === '示意图', JSON.stringify(b));

  // C. 灯箱：点击 md 图 → 打开 → Esc 关闭
  await page.click('.ac-md-img');
  await page.waitForTimeout(300);
  const lb1 = await page.evaluate(() => {
    const lb = document.getElementById('agentLightbox');
    return lb ? { hidden: lb.hidden, src: lb.querySelector('.ac-lb-img').src.slice(0, 30), cap: lb.querySelector('.ac-lb-cap').textContent } : null;
  });
  check('灯箱打开+图+说明', lb1 && !lb1.hidden && lb1.src.indexOf('data:image') === 0, JSON.stringify(lb1));
  await page.keyboard.press('Escape');
  await page.waitForTimeout(200);
  const lb2 = await page.evaluate(() => { const lb = document.getElementById('agentLightbox'); return lb ? lb.hidden : 'missing'; });
  check('Esc 关闭灯箱', lb2 === true, String(lb2));

  // D. 真实发送图片 → 历史回读缩略图
  await page.locator('#agentFileInput').setInputFiles('/tmp/probe_img.png');
  await page.waitForTimeout(800);
  const stripN = await page.locator('#agentImgStrip .ac-img-chip, .ac-img-strip .ac-img-chip, [id*="mgStrip"] .ac-img-chip').count();
  await page.locator('#agentInput').fill('请只回复「收到」两个字，不要调用任何工具');
  await page.locator('#agentSend').click();
  // 等待回合结束（sending 复位）
  const t0 = Date.now();
  let sent = false;
  while (Date.now() - t0 < 120000) {
    const busy = await page.evaluate(() => { const app = document.getElementById('agentChatApp').__agentChatApp; return app && app.sending; });
    if (!busy) { sent = true; break; }
    await page.waitForTimeout(1500);
  }
  check('图片消息发送完成', sent);
  const sid = await page.evaluate(() => document.getElementById('agentChatApp').__agentChatApp.sessionId);
  // 重新打开会话 → 历史渲染应带 meta_json.images
  await page.evaluate((s) => document.getElementById('agentChatApp').__agentChatApp.openSession(s), sid);
  await page.waitForTimeout(2000);
  const hist = await page.evaluate(() => {
    const imgs = [...document.querySelectorAll('.ac-msg-user .ac-msg-imgs .ac-msg-img')];
    return { count: imgs.length, last: imgs.length ? imgs[imgs.length - 1].src.slice(0, 22) : '' };
  });
  check('历史回读图片缩略图', hist.count >= 1, JSON.stringify(hist) + ' sid=' + sid);

  check('零 JS 错误', errors.length === 0, errors.slice(0, 3).join(';'));
  console.log('--- ' + results.filter(r => r.ok).length + '/' + results.length + ' PASS ---');
  await browser.close();
  process.exit(results.every(r => r.ok) ? 0 : 1);
})().catch(e => { console.log('FATAL', e); process.exit(1); });
