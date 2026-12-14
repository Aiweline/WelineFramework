const { chromium } = require('playwright');
const BASE = 'https://p05113ef3.test.weline.com';
(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));

  // 1. 流程画布首页
  await page.goto(BASE + '/agent/frontend/flow', { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForTimeout(4000);
  await page.screenshot({ path: '/tmp/ux_flow_list.png', fullPage: false });

  // 2. 打开一个流程
  const item = page.locator('.af-flow-item').first();
  if (await item.count()) {
    await item.click();
    await page.waitForTimeout(2500);
    await page.screenshot({ path: '/tmp/ux_flow_canvas.png', fullPage: false });

    // 3. 展开一个节点卡
    const expandBtn = page.locator('[data-action="expand"], .af-node-expand, button:has-text("展开")').first();
    if (await expandBtn.count()) { await expandBtn.click(); await page.waitForTimeout(1200); }
    await page.screenshot({ path: '/tmp/ux_flow_node.png', fullPage: false });

    // 4. 打开聊天抽屉（节点对话）
    const chatBtn = page.locator('button:has-text("对话"), button:has-text("助手"), [data-action="chat"]').first();
    if (await chatBtn.count()) { await chatBtn.click(); await page.waitForTimeout(1200); }
    await page.screenshot({ path: '/tmp/ux_flow_drawer.png', fullPage: false });
  }

  // 5. 聊天页
  await page.goto(BASE + '/agent/frontend/chat', { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForTimeout(4000);
  await page.screenshot({ path: '/tmp/ux_chat.png', fullPage: false });

  // 6. 聊天页打开会话
  const sess = page.locator('.ac-session-item, [data-session-id], .session-item').first();
  if (await sess.count()) { await sess.click(); await page.waitForTimeout(2000); }
  await page.screenshot({ path: '/tmp/ux_chat_session.png', fullPage: false });

  console.log('JS errors:', JSON.stringify(errors));
  await browser.close();
})();
