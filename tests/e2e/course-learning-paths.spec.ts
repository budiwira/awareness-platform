import { expect, test, type Page } from '@playwright/test';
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

async function expectNoOverflow(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

async function expectNoSeriousAxe(page: Page) {
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(fixture.password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

test('Platform authors a Learning Path and Tenant reads only the active catalogue', async ({ page }) => {
  test.setTimeout(300_000);
  page.setDefaultTimeout(12_000);
  const browserErrors = collectBrowserErrors(page);

  await page.goto('/platform/learning-paths');
  await expect(page.getByRole('heading', { name: 'Learning Paths', exact: true })).toBeVisible();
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
  const create = page.getByRole('link', { name: 'Buat Learning Path' }).first();
  await create.focus();
  await expect(create).toBeFocused();
  await create.press('Enter');
  await page.getByLabel('Kode stabil').fill('e1-browser-foundations');
  await page.getByLabel('Nama Path').fill('Fondasi Keamanan Browser');
  await page.getByLabel('Deskripsi').fill('Urutan pembelajaran aman untuk pengujian E1.');
  await page.getByRole('button', { name: 'Buat Draft' }).click();
  await expect(page).toHaveURL(/\/platform\/learning-paths\/\d+\/edit$/);
  const pathId = page.url().match(/learning-paths\/(\d+)\/edit$/)?.[1];
  expect(pathId).toBeTruthy();

  const picker = page.getByLabel('Pilih Course');
  const values = await Promise.all([
    picker.locator('option').filter({ hasText: 'Course Keamanan E2E' }).getAttribute('value'),
    picker.locator('option').filter({ hasText: 'Recurring Awareness E2E' }).getAttribute('value'),
  ]);
  expect(values.every(Boolean)).toBe(true);
  expect(values.length).toBe(2);
  await picker.selectOption(values[0]!);
  await page.getByRole('button', { name: 'Tambah Course' }).click();
  await picker.selectOption(values[1]!);
  await page.getByRole('button', { name: 'Tambah Course' }).click();
  await expect(page.getByText('Wajib', { exact: true })).toHaveCount(2);
  await page.getByRole('button', { name: /^Naikkan / }).last().click();
  await page.getByRole('button', { name: 'Simpan urutan Course' }).click();
  await expect(page.getByText('Urutan Course berhasil disimpan.')).toBeVisible();
  await expect(page.getByText('Siap diaktifkan')).toBeVisible();
  await expectNoSeriousAxe(page);

  await page.getByRole('button', { name: 'Aktifkan Path' }).click();
  await expect(page.getByText('Perubahan hanya untuk penugasan mendatang')).toBeVisible();
  await page.getByLabel('Nama Path').fill('Fondasi Keamanan Browser Aktif');
  await page.getByRole('button', { name: 'Simpan detail' }).click();
  await expect(page.getByText('Detail Learning Path berhasil diperbarui.')).toBeVisible();

  await login(page, fixture.adminEmail);
  await page.goto('/tenant/learning-paths');
  await expect(page.getByRole('heading', { name: 'Learning Path aktif' })).toBeVisible();
  await expect(page.getByText('Gunakan Penugasan Learning Path untuk menetapkan snapshot kepada learner.')).toBeVisible();
  await expect(page.getByText(/akan tersedia pada fase E2/i)).toHaveCount(0);
  await expect(page.getByText('Fondasi Keamanan Browser Aktif')).toBeVisible();
  expect((await page.request.get(`/platform/learning-paths/${pathId}/edit`)).status()).toBe(403);
  await expect(page.getByRole('button', { name: /Simpan|Aktifkan|Nonaktifkan/ })).toHaveCount(0);
  await expectNoOverflow(page);
  await expectNoSeriousAxe(page);

  await login(page, fixture.platformEmail);
  await page.goto(`/platform/learning-paths/${pathId}/edit`);
  await page.getByRole('button', { name: 'Nonaktifkan Path' }).click();
  await expect(page.getByText('Path tetap tersimpan dan dapat diaktifkan kembali')).toBeVisible();
  await page.goto('/platform/learning-paths');
  await expect(page.getByText('Tidak aktif').first()).toBeVisible();
  expect(browserErrors).toEqual([]);
});

test('Learner has no Learning Path catalogue access', async ({ page }) => {
  await login(page, fixture.learnerEmail);
  expect((await page.request.get('/tenant/learning-paths')).status()).toBe(403);
  expect((await page.request.get('/platform/learning-paths')).status()).toBe(403);
});
