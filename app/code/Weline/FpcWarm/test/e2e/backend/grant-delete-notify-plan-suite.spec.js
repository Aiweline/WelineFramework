/**
 * Weline_FpcWarm 计划链路：授权列表可见删除，已删除墓碑不再提供复制 token。
 *
 * @weline-e2e-spec { module: Weline_FpcWarm, type: flow, layer: backend }
 */
const {
  test,
  expect,
  loginAsAdmin,
  gotoBackend,
} = require('../../../../../../../tests/e2e/framework');

test.describe('FpcWarm grant delete plan suite', () => {
  test('grant list exposes delete and keeps deleted tombstone', async ({ page }) => {
    await loginAsAdmin(page, { timeout: 90000 });
    await gotoBackend(page, 'fpcwarm/backend/fpcwarm?tab=grant', {
      timeout: 60000,
      settleMs: 800,
    });
    await expect(page.locator('table.fw-grant-table')).toBeVisible({ timeout: 20000 });
    await expect(page.getByRole('button', { name: '删除' }).first()).toBeVisible();

    const deleted = page.locator('table.fw-grant-table tbody tr').filter({ hasText: '已删除' }).first();
    if (await deleted.count()) {
      await expect(deleted.getByRole('button', { name: '复制 token' })).toHaveCount(0);
      await expect(deleted.getByText('授权已删除，协助方再次查看会得知原站已删除')).toBeVisible();
    }

    await gotoBackend(page, 'fpcwarm/backend/fpcwarm?tab=assist', {
      timeout: 60000,
      settleMs: 800,
    });
    const originDeleted = page.locator('[data-fw-assist-row]').filter({ hasText: '被协助方已删除' }).first();
    if (await originDeleted.count()) {
      await expect(originDeleted.getByRole('button', { name: '预热' })).toHaveCount(0);
      await expect(originDeleted.getByText('被协助方已删除该授权，不再尝试预热。')).toBeVisible();
    }
  });
});
