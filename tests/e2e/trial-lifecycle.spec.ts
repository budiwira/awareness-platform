import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const viewports = [
  { name: 'mobile', width: 390, height: 844 },
  { name: 'tablet', width: 768, height: 1024 },
  { name: 'desktop', width: 1440, height: 1000 },
];

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.getByLabel('Password', { exact: true }).fill('password');
  await page.getByRole('button', { name: 'Sign In' }).click();
}

async function expectQuality(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
  const axe = await new AxeBuilder({ page }).analyze();
  expect(axe.violations.filter(v => ['serious', 'critical'].includes(v.impact ?? ''))).toEqual([]);
}

async function setTheme(page: Page, theme: 'light' | 'dark') {
  if (await page.locator('html').getAttribute('data-theme') !== theme) {
    await page.getByRole('button', { name: 'Ganti tema' }).click();
  }
  await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
}

test('mandatory onboarding is responsive, keyboard accessible, and completes once', async ({ page }, testInfo) => {
  const consoleErrors: string[] = [];
  const serverErrors: string[] = [];
  page.on('console', message => message.type() === 'error' && consoleErrors.push(message.text()));
  page.on('response', response => response.status() >= 500 && serverErrors.push(`${response.status()} ${response.url()}`));

  const suffix = testInfo.project.name === 'mobile' ? '-mobile' : '';
  await login(page, `trial-onboarding${suffix}@e2e.local`);
  await expect(page).toHaveURL(/\/onboarding$/);

  for (const viewport of viewports) {
    await page.setViewportSize(viewport);
    await expect(page.getByRole('heading', { name: 'Lengkapi organisasi Anda.' })).toBeVisible();
    await expect(page.getByLabel('Nama organisasi')).toBeVisible();
    await expectQuality(page);
  }

  await page.setViewportSize(viewports[0]);
  await page.getByLabel('Nama organisasi').focus();
  await expect(page.getByLabel('Nama organisasi')).toBeFocused();
  await page.getByLabel('Nama organisasi').fill('E2E Onboarded Organization');
  await page.getByRole('button', { name: 'Simpan dan buka dashboard' }).click();
  await expect(page).toHaveURL(/\/tenant\/dashboard$/);
  await page.setViewportSize(viewports[2]);
  await expect(page.locator('header').getByText('E2E Onboarded Organization')).toBeVisible();

  expect(consoleErrors).toEqual([]);
  expect(serverErrors).toEqual([]);
});

test('active near-expiry Trial dashboard and pending request adapt without refresh', async ({ page }, testInfo) => {
  const suffix = testInfo.project.name === 'mobile' ? '-mobile' : '';
  await login(page, `trial-active${suffix}@e2e.local`);
  await expect(page).toHaveURL(/\/tenant\/dashboard$/);

  for (const viewport of viewports) {
    await page.setViewportSize(viewport);
    await expect(page.getByText('Free Trial').first()).toBeVisible();
    await expect(page.getByText(/hari tersisa/).first()).toBeVisible();
    await expectQuality(page);
  }

  await setTheme(page, 'light');
  await page.setViewportSize(viewports[0]);
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');

  await page.getByRole('link', { name: 'Lihat paket' }).first().click();
  await expect(page).toHaveURL(/\/tenant\/billing$/);
  await page.getByRole('button', { name: 'Ajukan Permintaan' }).click();
  await page.getByLabel('Pilih Package').selectOption({ index: 1 });
  await page.getByRole('button', { name: 'Kirim Permintaan' }).click();
  await expect(page.getByText(/sedang ditinjau/).first()).toBeVisible();
  await expect(page.getByRole('button', { name: 'Lihat status permintaan' })).toBeDisabled();
  await expectQuality(page);
});

test('expired Trial has restricted dashboard and correct billing state', async ({ page }) => {
  await login(page, 'trial-expired@e2e.local');
  await expect(page).toHaveURL(/\/tenant\/dashboard$/);

  for (const viewport of viewports) {
    await page.setViewportSize(viewport);
    await expect(page.getByText('Free Trial Anda telah berakhir')).toBeVisible();
    await expect(page.getByText(/Data organisasi tetap tersimpan/).first()).toBeVisible();
    await expect(page.getByRole('link', { name: 'Lihat paket & ajukan upgrade' }).first()).toBeVisible();
    await expectQuality(page);
  }

  await page.getByRole('link', { name: 'Lihat paket & ajukan upgrade' }).first().click();
  await expect(page).toHaveURL(/\/tenant\/billing$/);
  await expect(page.getByText('Trial', { exact: true }).first()).toBeVisible();
  await expect(page.getByText('Berakhir', { exact: true }).first()).toBeVisible();
  await expect(page.getByText('Starter', { exact: true })).toHaveCount(0);
  await expectQuality(page);
});
