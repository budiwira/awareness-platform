import { expect, test, type Browser, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'node:fs';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/course.json', 'utf8'));

function collectBrowserErrors(page: Page) {
  const errors: string[] = [];
  page.on('console', message => { if (message.type() === 'error') errors.push(`console: ${message.text()}`); });
  page.on('pageerror', error => errors.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) errors.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => { if (request.failure()?.errorText !== 'net::ERR_ABORTED') errors.push(`failed: ${request.url()}`); });
  return errors;
}

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(fixture.password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function expectNoOverflow(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

async function expectNoSeriousAxe(page: Page) {
  await page.waitForTimeout(250);
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

async function createUnit(page: Page, code: string, name: string) {
  await page.getByRole('button', { name: 'Tambah Unit' }).first().click();
  const dialog = page.getByRole('dialog', { name: 'Tambah Unit' });
  await dialog.getByLabel('Kode Unit').fill(code);
  await dialog.getByLabel('Nama Unit').fill(name);
  await dialog.getByRole('button', { name: 'Simpan Unit' }).click();
  await expect(dialog).not.toBeVisible();
  await expect(page.getByText(name, { exact: true }).first()).toBeVisible();
}

test('Tenant Admin manages Organizational Units and current membership', async ({ page }) => {
  test.setTimeout(180_000);
  const browserErrors = collectBrowserErrors(page);
  await login(page, fixture.adminEmail);
  await page.goto('/tenant/organization');
  await expect(page.getByRole('heading', { name: 'Organisasi', exact: true })).toBeVisible();
  await expect(page.getByText('Foreign Legal E2E')).toHaveCount(0);

  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) await page.getByRole('button', { name: 'Ganti tema' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expectNoOverflow(page);
    }
    await expectNoSeriousAxe(page);
  }

  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.setViewportSize({ width: 1440, height: 900 });
  const add = page.getByRole('button', { name: 'Tambah Unit' }).first();
  await add.focus();
  await expect(add).toBeFocused();
  await add.press('Enter');
  await expect(page.getByRole('dialog', { name: 'Tambah Unit' }).getByLabel('Kode Unit')).toBeFocused();
  await page.getByRole('dialog', { name: 'Tambah Unit' }).getByRole('button', { name: 'Batal' }).click();

  await createUnit(page, 'finance-e2e', 'Finance E2E');
  await createUnit(page, 'hr-e2e', 'HR E2E');
  const financeRow = page.getByRole('row').filter({ hasText: 'Finance E2E' });
  await financeRow.getByRole('button', { name: 'Edit' }).click();
  const editDialog = page.getByRole('dialog', { name: 'Edit Unit' });
  await editDialog.getByLabel('Nama Unit').fill('Finance & Treasury E2E');
  await editDialog.getByRole('button', { name: 'Simpan Unit' }).click();

  await page.getByRole('button', { name: /Members/ }).click();
  const memberRow = page.getByRole('row').filter({ hasText: 'E2E Course Learner' });
  await memberRow.getByRole('button', { name: /Tetapkan Unit|Ubah Unit/ }).click();
  let membershipDialog = page.getByRole('dialog', { name: 'Tetapkan Unit' });
  await membershipDialog.getByLabel('Cari Unit').fill('Finance');
  await membershipDialog.getByText('Finance & Treasury E2E', { exact: true }).click();
  await membershipDialog.getByRole('button', { name: 'Simpan Keanggotaan' }).click();
  await expect(memberRow.getByText('Finance & Treasury E2E')).toBeVisible();

  await memberRow.getByRole('button', { name: 'Ubah Unit' }).click();
  membershipDialog = page.getByRole('dialog', { name: 'Tetapkan Unit' });
  await membershipDialog.getByText('HR E2E', { exact: true }).click();
  await membershipDialog.getByRole('button', { name: 'Simpan Keanggotaan' }).click();
  await expect(memberRow.getByText('HR E2E')).toBeVisible();
  await page.getByLabel('Unit', { exact: true }).selectOption({ label: 'HR E2E' });
  await page.getByRole('button', { name: 'Terapkan' }).click();
  await expect(page.getByText('E2E Course Learner', { exact: true }).first()).toBeVisible();
  await page.getByLabel('Unit', { exact: true }).selectOption('');
  await page.getByRole('button', { name: 'Terapkan' }).click();
  await memberRow.getByRole('button', { name: 'Hapus Unit' }).click();
  await expect(memberRow.getByText('Unassigned')).toBeVisible();

  await page.getByRole('button', { name: /Units/ }).click();
  const hrRow = page.getByRole('row').filter({ hasText: 'HR E2E' });
  await hrRow.getByRole('button', { name: 'Nonaktifkan' }).click();
  const confirmation = page.getByRole('dialog', { name: 'Nonaktifkan HR E2E?' });
  await expect(confirmation.getByText('Keanggotaan tetap dipertahankan', { exact: false })).toBeVisible();
  await confirmation.getByRole('button', { name: 'Nonaktifkan Unit' }).click();
  await expect(hrRow.getByText('Tidak aktif')).toBeVisible();
  await page.getByRole('button', { name: /Members/ }).click();
  await memberRow.getByRole('button', { name: 'Tetapkan Unit' }).click();
  membershipDialog = page.getByRole('dialog', { name: 'Tetapkan Unit' });
  await membershipDialog.getByLabel('Cari Unit').fill('HR E2E');
  await expect(membershipDialog.getByText('HR E2E', { exact: true })).toHaveCount(0);
  await membershipDialog.getByRole('button', { name: 'Batal' }).click();
  await page.getByRole('button', { name: /Units/ }).click();
  await hrRow.getByRole('button', { name: 'Aktifkan' }).click();
  await page.getByRole('dialog', { name: 'Aktifkan kembali HR E2E?' }).getByRole('button', { name: 'Aktifkan Unit' }).click();
  await expect(hrRow.getByText('Aktif', { exact: true })).toBeVisible();

  await expectNoOverflow(page);
  await expectNoSeriousAxe(page);
  expect(browserErrors).toEqual([]);
});

test('Learner cannot access Organization management', async ({ browser }: { browser: Browser }) => {
  const context = await browser.newContext();
  const page = await context.newPage();
  await login(page, fixture.learnerEmail);
  expect((await page.request.get('/tenant/organization')).status()).toBe(403);
  await context.close();
});
