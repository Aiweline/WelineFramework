/** @weline-e2e-spec { module: Weline_Checkout, type: flow, layer: frontend } */
const path = require('path');
const { execFileSync } = require('child_process');
const {
  test,
  expect,
  gotoFrontend,
  loginAsAdmin,
  moduleDescribe,
  moduleCase,
  installBackendBrowserGuards,
  openBackendMenuBySource,
  waitForBackendShellReady,
  BACKEND_FATAL_PATTERN,
} = require('../../../../../../../tests/e2e/framework');

const ROOT_DIR = path.resolve(__dirname, '../../../../../../..');
const FIXTURE = path.resolve(__dirname, 'commerce-r43-storefront-fixture.php');

function runFixture(payload) {
  let output;
  try {
    output = execFileSync('php', [FIXTURE], {
      cwd: ROOT_DIR,
      input: JSON.stringify(payload),
      encoding: 'utf8',
      stdio: ['pipe', 'pipe', 'pipe'],
      env: {
        ...process.env,
        // 夹具守卫要求显式声明隔离库（本项目 dev 库即 mig_clone_* 克隆库）。
        WELINE_E2E_ISOLATED_DB: '1',
        NO_COLOR: '1',
        FORCE_COLOR: '0',
        TERM: 'dumb',
      },
    });
  } catch (error) {
    const stdout = String(error && error.stdout || '');
    const parsed = stdout.trim().split(/\n/).filter(Boolean).pop();
    let detail = stdout || String(error && (error.stderr || error.message) || error);
    try {
      const body = JSON.parse(parsed || '{}');
      // inspect 以 exit 1 表达 ok:false，但 data 仍是有效巡检结果，交给断言判读。
      if (payload && payload.action === 'inspect' && body && typeof body === 'object' && body.data) {
        return body;
      }
      detail = JSON.stringify(body);
    } catch (_) {
    }
    throw new Error(`fixture_exec_failed:${detail}`);
  }
  const result = JSON.parse(String(output).trim().split(/\n/).filter(Boolean).pop() || '{}');
  if (!result.ok) {
    throw new Error(result.error || output);
  }
  return result;
}

function apiSucceeded(result) {
  const payload = result && typeof result === 'object' && result.data && typeof result.data === 'object'
    ? result.data
    : result;
  return !!(result && result.success === true || payload && payload.success === true);
}

async function clearGuestCartViaBrowser(page) {
  const cookies = await page.context().cookies();
  if (!cookies.some(cookie => cookie.name === 'weline_cart_guest_token')) {
    return { skipped: true, reason: 'guest_token_cookie_missing' };
  }
  await gotoFrontend(page, '/weline_product/frontend/catalog/index', {
    timeout: 60000,
    settleMs: 300,
  });
  const result = await page.evaluate(async () => {
    let apiClient = window.Weline && window.Weline.Api;
    if ((!apiClient || typeof apiClient.resource !== 'function')
      && window.Weline && typeof window.Weline.load === 'function') {
      apiClient = await window.Weline.load('api');
    }
    if (!apiClient || typeof apiClient.resource !== 'function') {
      return { success: false, error_code: 'weline_api_unavailable' };
    }
    const cart = await apiClient.resource('cart');
    if (!cart || typeof cart.clear !== 'function') {
      return { success: false, error_code: 'cart_clear_v2_unavailable' };
    }
    try {
      return await cart.clear({}, { useProxy: false });
    } catch (error) {
      return { success: false, error_code: String(error && (error.message || error)) };
    }
  });
  if (!apiSucceeded(result)) {
    throw new Error(`browser_cart_clear_failed:${JSON.stringify(result)}`);
  }
  return result;
}

const MODULE = 'Weline_Checkout';

moduleDescribe(test, MODULE, 'R4.3 真实商城纵切', () => {
  moduleCase(
    test,
    { module: MODULE, id: 'CK-R43-STORE-101' },
    '持久化商品经真实 WebUI 加购、结账并从后台菜单回查订单',
    async ({ page }) => {
      test.setTimeout(420000);
      const prepared = runFixture({ action: 'prepare' });
      const fixture = prepared.fixture;
      const guards = installBackendBrowserGuards(page);
      let checkoutGroupUuid = '';
      let orderUuid = '';
      let browserCartCleared = false;

      try {
        // 全量目录 336+ 商品，任何排序下夹具商品都可能落在十几页之后（实测
        // name_asc 排第 13 页）。fixture 为每个 run 建私有分类，分类页只列
        // 链接商品，卡片恒在第一页。
        await gotoFrontend(page, `/category/${fixture.category_path}`, {
          timeout: 60000,
          settleMs: 500,
        });
        const catalog = page.locator('[data-storefront-listing="1"]');
        await expect(catalog).toBeVisible();
        // 商品卡片 testid 为 weline-product-card；offer_uuid 落在卡内
        // 加购按钮（data-action="add"）上，不在卡片根节点。
        const card = catalog.locator(
          `[data-testid="weline-product-card"]:has([data-global-offer-uuid="${fixture.offer_uuid}"])`,
        );
        await expect(card).toHaveCount(1);
        await expect(card).toContainText(fixture.name);
        await expect(card).toContainText(fixture.price_label);

        // Cookie 同意条可能遮挡加购点击；出现则点「稍后」关闭。
        const consentBanner = page.locator('[data-testid="consent-banner"]');
        if (await consentBanner.waitFor({ state: 'visible', timeout: 3000 }).then(() => true).catch(() => false)) {
          await consentBanner.locator('[data-consent-dismiss]').click();
        }

        await card.locator('[data-action="add"]').click();
        // needs_selection 商品会先弹「选择规格并加购」对话框，需在对话框内再确认一次。
        const specDialog = page.getByRole('dialog', { name: '选择规格并加购' });
        const dialogOpened = await specDialog
          .waitFor({ state: 'visible', timeout: 8000 })
          .then(() => true)
          .catch(() => false);
        if (dialogOpened) {
          await specDialog.getByRole('button', { name: '加入购物车' }).click();
        }
        // 成功提示是追加到 body 的 .w-shopper-cart-added 浮层（可能自动消失）；
        // 确认出现后直接导航 /cart，避免浮层按钮竞态。
        await expect(page.locator('.w-shopper-cart-added')).toBeVisible({ timeout: 20000 });

        await gotoFrontend(page, '/cart', { timeout: 60000, settleMs: 500 });
        await expect(page.locator('[data-cart-content="1"]')).toBeVisible();
        await expect(page.locator('[data-cart-content="1"]')).toContainText(fixture.name);

        await page.locator('.weline-cart-shell__checkout').click();
        await expect(page).toHaveURL(/\/checkout(?:[/?#]|$)/, { timeout: 30000 });
        const checkout = page.locator('[data-testid="checkout-form-page"]');
        await expect(checkout).toBeVisible();
        // 国家/省市区由 w:theme:address 级联部件接管：province/city/district
        // 等 hidden 输入由部件内部状态回写，直接 fill/change 会被覆盖（且
        // hidden 元素 fill 会无限等待）。XZ 是夹具虚构国码，走官方
        // WelineThemeAddress.applyValues 注入；省市区无目录节点时部件保留
        // 手填文本，FormData 仍带出 province/city/district。
        await checkout.locator('input[name="name"]').fill('R43 Browser Buyer');
        await checkout.locator('input[name="phone"]').fill('13800138000');
        await checkout.locator('input[name="email"]').fill(`${fixture.run}@example.test`);
        await checkout.locator('input[name="postal_code"]').fill('100000');
        await checkout.locator('input[name="address1"]').fill('R43 Browser Street 101');

        await page.waitForFunction(() => window.WelineThemeAddress
          && typeof window.WelineThemeAddress.applyValues === 'function', null, { timeout: 30000 });
        const addressValues = {
          code: fixture.country_code,
          country: 'R43 Storefront Country',
          province: 'R43 Province',
          city: 'R43 City',
          district: 'R43 District',
        };
        const applyAddress = () => page.evaluate(async ({ code, country, province, city, district }) => {
          try {
            const ok = await window.WelineThemeAddress.applyValues('checkout-shipping-address', {
              country_code: code,
              country,
              province,
              city,
              district,
            });
            return { ok: ok === true };
          } catch (error) {
            return { ok: false, error: String(error && (error.message || error)) };
          }
        }, addressValues);
        // 结账 JS 监听 province/city/district 的 change 触发软刷新重新报价；
        // applyValues 不派发 change（真实用户点选下级地区才派发），补发等价事件。
        const dispatchAddressChange = () => page.evaluate(() => {
          ['province', 'city', 'district'].forEach((name) => {
            const input = document.querySelector(
              '[data-testid="checkout-form-page"] input[name="' + name + '"]');
            if (input) {
              input.dispatchEvent(new Event('change', { bubbles: true }));
            }
          });
        });
        const readCountryCode = () => page.evaluate(() => {
          const input = document.querySelector(
            '[data-testid="checkout-form-page"] input[name="country_code"]');
          return input ? String(input.value || '').trim().toUpperCase() : '';
        });

        // 地址部件 bootAddress 的种子 applyCascade 是异步的，可能晚于本处
        // applyValues 落地并把国家重置回 CN（e2e 实证漂移）。轮询复核：
        // 漂移则重设并重发 change，直到 country_code 稳定为夹具国码。
        const shipping = checkout.locator(`input[name="shipping_method"][value="${fixture.service_code}"]`);
        const expectedCountry = fixture.country_code.toUpperCase();
        const settleDeadline = Date.now() + 90000;
        let countrySettled = false;
        while (Date.now() < settleDeadline) {
          const applied = await applyAddress();
          expect(applied.ok, `checkout address applyValues failed: ${JSON.stringify(applied)}`).toBe(true);
          await dispatchAddressChange();
          // 等软刷新报价 + 部件异步回写沉降，再复核 country_code。
          await page.waitForTimeout(2500);
          if ((await readCountryCode()) === expectedCountry) {
            await page.waitForTimeout(1500);
            if ((await readCountryCode()) === expectedCountry) {
              countrySettled = true;
              break;
            }
          }
        }
        expect(countrySettled, 'checkout country_code did not settle to fixture country').toBe(true);
        await expect(shipping).toBeVisible({ timeout: 30000 });
        await shipping.check();
        const payment = checkout.locator(`input[name="payment_method"][value="${fixture.payment_method}"]`);
        await expect(payment).toBeVisible({ timeout: 30000 });
        await payment.check();
        await expect(checkout.locator('[data-submit]')).toBeEnabled();
        await checkout.locator('[data-submit]').click();

        await expect(page).toHaveURL(/\/checkout\/success\?/, { timeout: 60000 });
        const success = page.locator('[data-testid="checkout-success"]');
        await expect(success).toBeVisible();
        orderUuid = (await success.getAttribute('data-order-uuid')) || '';
        checkoutGroupUuid = (await success.getAttribute('data-checkout-group-uuid')) || '';
        expect(orderUuid).toMatch(/^[a-f0-9-]{36}$/i);
        expect(checkoutGroupUuid).toMatch(/^[a-f0-9-]{36}$/i);
        await expect(success).toContainText(fixture.total_label);

        const inspected = runFixture({
          action: 'inspect',
          fixture,
          order_uuid: orderUuid,
          checkout_group_uuid: checkoutGroupUuid,
        }).data;
        expect(inspected).toMatchObject({
          product_count: 1,
          product_status: 'published',
          offer_count: 1,
          offer_status: 'published',
          checkout_group_count: 1,
          order_count: 1,
          order_item_count: 1,
          order_status: 'paid',
          shipping_method: fixture.service_code,
          session_found: true,
          session_state: 'submitted',
        });
        expect(Number(inspected.order_grand_total)).toBe(133.9);
        expect(inspected.order_number).toBeTruthy();

        await clearGuestCartViaBrowser(page);
        browserCartCleared = true;

        await loginAsAdmin(page, { timeout: 90000, settleMs: 800 });
        await openBackendMenuBySource(page, 'Weline_Order::order_list', {
          title: '订单列表',
          parentSources: ['Weline_Backend::order_group'],
          urlIncludes: '/order/backend/order/index',
        });
        await waitForBackendShellReady(page);
        const management = page.locator('[data-testid="order-management"]');
        await expect(management).toBeVisible();
        const search = page.locator('input[name="keyword"]');
        await search.fill(inspected.order_number);
        await Promise.all([
          page.waitForURL(url => decodeURIComponent(url.toString()).includes(inspected.order_number)),
          search.press('Enter'),
        ]);
        await waitForBackendShellReady(page);
        await expect(page.getByText(inspected.order_number, { exact: true })).toBeVisible();
        await expect(page.locator('body')).not.toContainText(BACKEND_FATAL_PATTERN);
        guards.assertClean();
      } finally {
        const cleanupFailures = [];
        if (!browserCartCleared) {
          try {
            if (/\/admin(?:[/?#]|$)/i.test(new URL(page.url()).pathname)) {
              await gotoFrontend(page, '/', { timeout: 60000, settleMs: 300 });
            }
            await clearGuestCartViaBrowser(page);
          } catch (error) {
            cleanupFailures.push(`guest_cart:${error && (error.stack || error.message || error)}`);
          }
        }
        try {
          const cleanup = runFixture({
            action: 'cleanup',
            fixture,
            order_uuid: orderUuid,
            checkout_group_uuid: checkoutGroupUuid,
          }).data;
          expect(cleanup.remaining).toEqual(Object.fromEntries(
            Object.keys(cleanup.remaining).map(key => [key, 0]),
          ));
          expect(cleanup.payment_preimage).toMatchObject({
            system_config_business_exact: true,
            payment_method_exact: true,
            version_ids_monotonic: true,
            hash_exact: true,
          });
        } catch (error) {
          cleanupFailures.push(`fixture:${error && (error.stack || error.message || error)}`);
        }
        expect(cleanupFailures, `R4.3 cleanup failures:\n${cleanupFailures.join('\n')}`).toEqual([]);
      }
    },
  );
});
