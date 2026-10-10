import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const password = 'password';

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function verifyResponsiveThemes(page: Page) {
  const closeToasts = page.getByRole('button', { name: 'Tutup notifikasi' });
  if (await closeToasts.count()) {
    await closeToasts.first().click();
  }
  await page.waitForTimeout(300);
  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) {
      await page.getByRole('button', { name: 'Ganti tema' }).click();
    }
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    await page.waitForTimeout(300);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
      expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
    }
  }
}

test('immutable scenario revision authoring pins tenant history and archive semantics', async ({ page, isMobile }) => {
  test.skip(isMobile, 'Matriks viewport dikendalikan eksplisit dalam journey ini.');
  test.setTimeout(300_000);
  const failures: string[] = [];
  page.on('pageerror', error => failures.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) failures.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => { if (request.failure()?.errorText !== 'net::ERR_ABORTED') failures.push(`failed: ${request.url()}`); });

  const revisionOneTitle = 'E2E Immutable Credential Response';
  const revisionTwoTitle = 'E2E Immutable Credential Response Revised';

  await page.goto('/platform/ttx/scenarios/create');
  await page.getByLabel('Judul skenario').fill(revisionOneTitle);
  await page.getByLabel('Narasi skenario').fill('Akun penting menunjukkan akses yang tidak biasa.');
  await page.getByLabel('Tujuan latihan').fill('Latih validasi dan eskalasi insiden.');
  await page.getByLabel('Ruang lingkup').fill('Respons akun');
  await page.locator('label').filter({ hasText: 'EX-1' }).locator('input[type="checkbox"]').check();
  await page.getByRole('button', { name: 'Buat Draft Revision 1' }).click();
  await page.waitForURL(/\/platform\/ttx\/scenarios\/\d+\/edit/);
  await expect(page.getByText('Draft Revision 1', { exact: true }).first()).toBeVisible();
  await expect(page.getByText('Belum siap diterbitkan')).toBeVisible();

  await page.getByLabel('Judul inject').fill('Login administratif dari lokasi asing');
  await page.getByLabel('Isi inject').fill('Tim menerima peringatan autentikasi berisiko tinggi.');
  await page.locator('form').filter({ has: page.getByLabel('Judul inject') }).locator('label').filter({ hasText: 'EX-1' }).locator('input').check();
  await page.getByRole('button', { name: 'Tambah inject' }).click();
  await expect(page.getByText('Draft Revision 1 siap diterbitkan.')).toBeVisible();
  await page.getByRole('button', { name: 'Terbitkan Revision 1' }).click();
  await expect(page.getByText('Published Revision 1', { exact: true }).first()).toBeVisible();
  await expect(page.getByLabel('Judul skenario')).toBeDisabled();
  const scenarioId = page.url().match(/scenarios\/(\d+)\/edit/)?.[1];
  expect(scenarioId).toBeTruthy();

  await login(page, 'admin@e2e.local');
  await page.goto('/tenant/ttx/scenarios');
  await expect(page.getByRole('heading', { name: revisionOneTitle })).toBeVisible();
  await expect(page.locator('select')).toHaveCount(0);
  await expect(page.getByText('Draft Revision')).toHaveCount(0);
  await page.locator('article').filter({ hasText: revisionOneTitle }).getByRole('button', { name: 'Gunakan skenario' }).click();
  await page.waitForURL(/\/tenant\/ttx\/exercises\/\d+/);
  const historicalExerciseUrl = page.url();
  await expect(page.getByText(revisionOneTitle, { exact: true }).first()).toBeVisible();

  await login(page, 'superadmin@platform.local');
  await page.goto(`/platform/ttx/scenarios/${scenarioId}/edit`);
  await page.getByRole('button', { name: 'Buat Draft' }).click();
  await expect(page.getByText('Draft Revision 2', { exact: true }).first()).toBeVisible();
  await page.getByLabel('Judul skenario').fill(revisionTwoTitle);
  await page.getByRole('button', { name: 'Simpan draft' }).click();
  await page.getByRole('button', { name: 'Edit', exact: true }).click();
  await page.getByLabel('Isi inject').fill('Revision dua meminta validasi sesi dan rotasi kredensial.');
  await page.getByRole('button', { name: 'Simpan inject' }).click();
  await page.getByRole('button', { name: 'Terbitkan Revision 2' }).click();
  await expect(page.getByText('Published Revision 2', { exact: true }).first()).toBeVisible();
  await expect(page.getByText('Revision 1', { exact: true })).toBeVisible();
  await expect(page.getByLabel('Judul skenario')).toBeDisabled();
  await verifyResponsiveThemes(page);

  await login(page, 'admin@e2e.local');
  await page.goto('/tenant/ttx/scenarios');
  await expect(page.getByRole('heading', { name: revisionTwoTitle })).toBeVisible();
  await verifyResponsiveThemes(page);
  await page.locator('article').filter({ hasText: revisionTwoTitle }).getByRole('button', { name: 'Gunakan skenario' }).click();
  await page.waitForURL(/\/tenant\/ttx\/exercises\/\d+/);
  const newExerciseUrl = page.url();
  expect(newExerciseUrl).not.toBe(historicalExerciseUrl);
  await expect(page.getByText(revisionTwoTitle, { exact: true }).first()).toBeVisible();
  await page.goto(historicalExerciseUrl);
  await expect(page.getByText(revisionOneTitle, { exact: true }).first()).toBeVisible();

  await login(page, 'superadmin@platform.local');
  await page.goto(`/platform/ttx/scenarios/${scenarioId}/edit`);
  await page.getByRole('button', { name: 'Arsipkan' }).click();
  await page.waitForURL('**/platform/ttx/scenarios');
  await expect(page.locator('article').filter({ hasText: revisionTwoTitle }).getByText('Arsip', { exact: true })).toBeVisible();
  await verifyResponsiveThemes(page);

  await login(page, 'admin@e2e.local');
  await page.goto('/tenant/ttx/scenarios');
  await expect(page.getByRole('heading', { name: revisionTwoTitle })).toHaveCount(0);
  await page.goto(historicalExerciseUrl);
  await expect(page.getByText(revisionOneTitle, { exact: true }).first()).toBeVisible();
  await page.goto(newExerciseUrl);
  await expect(page.getByText(revisionTwoTitle, { exact: true }).first()).toBeVisible();

  expect(failures).toEqual([]);
});
