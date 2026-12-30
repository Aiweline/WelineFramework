/**
 * Weline_FpcWarm：授权可删除，删除后列表标已删除且不再提供复制 token。
 *
 * @weline-e2e-spec { module: Weline_FpcWarm, type: flow, layer: backend }
 */
const {
  test,
  expect,
  loginAsAdmin,
  gotoBackend,
} = require('../../../../../../../tests/e2e/framework');

test.describe('FpcWarm grant delete notify', () => {
  test('UC-1 create then delete a disposable grant', async ({ page }) => {
    await loginAsAdmin(page, { timeout: 90000 });
    await gotoBackend(page, 'fpcwarm/backend/fpcwarm?tab=grant', {
      timeout: 60000,
      settleMs: 800,
    });

    await expect(page.locator('table.fw-grant-table')).toBeVisible({ timeout: 20000 });
    await expect(page.getByRole('button', { name: '删除' }).first()).toBeVisible();

    await page.locator('[data-fw-open="fw-grant-dialog"]').click();
    await expect(page.locator('#fw-grant-dialog')).toBeVisible();
    await page.locator('#fw-grant-website').selectOption('grocery');
    await page.locator('#fw-grant-dialog button[data-tone="primary"]').click();
    await expect(page.locator('#fw-issued-card')).toBeVisible({ timeout: 20000 });

    const newest = page.locator('table.fw-grant-table tbody tr').first();
    await expect(newest).toContainText('grocery');
    await expect(newest.getByRole('button', { name: '删除' })).toBeVisible();

    page.once('dialog', async (dialog) => {
      expect(dialog.message()).toContain('确认删除该授权');
      await dialog.accept();
    });
    await newest.getByRole('button', { name: '删除' }).click();

    const deletedRow = page.locator('table.fw-grant-table tbody tr').first();
    await expect(deletedRow).toContainText('grocery', { timeout: 20000 });
    await expect(deletedRow).toContainText('已删除');
    await expect(deletedRow.getByRole('button', { name: '复制 token' })).toHaveCount(0);
    await expect(deletedRow.getByRole('button', { name: '删除' })).toHaveCount(0);
    await expect(deletedRow.getByText('授权已删除，协助方再次查看会得知原站已删除')).toBeVisible();
  });
});
