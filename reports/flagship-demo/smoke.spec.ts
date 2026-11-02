import { expect, test, type Page } from '@playwright/test';

async function login(page: Page, email: string) {
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.getByLabel('Password', { exact: true }).fill('password');
  await page.getByRole('button', { name: /sign in/i }).click();
  await page.waitForURL('**/dashboard');
}

function captureRuntimeFailures(page: Page) {
  const failures: string[] = [];
  page.on('pageerror', (error) => failures.push(`pageerror: ${error.message}`));
  page.on('console', (message) => {
    if (message.type() === 'error') failures.push(`console: ${message.text()}`);
  });
  page.on('response', (response) => {
    if (response.status() >= 500) failures.push(`http ${response.status()}: ${response.url()}`);
  });
  return failures;
}

async function revealNavigation(page: Page) {
  const dashboard = page.getByRole('link', { name: 'Dashboard', exact: true }).first();
  if (!(await dashboard.isVisible())) {
    await page.getByRole('button', { name: 'Buka menu navigasi' }).click();
  }
  await expect(dashboard).toBeVisible();
}

test('Andi receives unified entitled learner navigation and untouched primary journeys', async ({ page }) => {
  const failures = captureRuntimeFailures(page);
  await login(page, 'andi.pratama@nusantara.demo.example');
  await revealNavigation(page);

  for (const label of ['Dashboard', 'Pembelajaran Saya', 'Security Labs (CTF)', 'Tabletop']) {
    await expect(page.getByRole('link', { name: label, exact: true }).first()).toBeVisible();
  }

  await page.getByRole('link', { name: 'Pembelajaran Saya', exact: true }).click();
  await expect(page.getByText('Waspada Phishing untuk Tim Finance', { exact: true }).first()).toBeVisible();

  await revealNavigation(page);
  await page.getByRole('link', { name: 'Security Labs (CTF)', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Security Labs', exact: true })).toBeVisible();
  await expect(page.getByText('SecurAware Demo — Parameter Objek Tidak Sah', { exact: true }).first()).toBeVisible();

  await page.getByRole('link', { name: 'Event CTF Saya', exact: true }).click();
  await expect(page.getByText('Event Aktif: Investigasi Individu', { exact: true }).first()).toBeVisible();

  await revealNavigation(page);
  await page.getByRole('link', { name: 'Tabletop', exact: true }).click();
  await expect(page.getByText('Sesi Utama: Kompromi Kredensial Finance', { exact: true }).first()).toBeVisible();
  expect(failures).toEqual([]);
});

test('Maya receives unified tenant administration and reporting navigation', async ({ page }) => {
  const failures = captureRuntimeFailures(page);
  await login(page, 'maya.santoso@nusantara.demo.example');
  await revealNavigation(page);

  for (const label of ['Dashboard', 'Pengguna', 'Penugasan Course', 'CTF Events', 'Tabletop', 'Laporan']) {
    await expect(page.getByRole('link', { name: label, exact: true }).first()).toBeVisible();
  }

  await page.getByRole('link', { name: 'CTF Events', exact: true }).click();
  await expect(page.getByText('Event Aktif: Investigasi Individu', { exact: true }).first()).toBeVisible();

  await page.getByRole('link', { name: 'Tabletop', exact: true }).click();
  await expect(page.getByText('Sesi Utama: Kompromi Kredensial Finance', { exact: true }).first()).toBeVisible();

  await page.getByRole('link', { name: 'Laporan', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Kinerja pembelajaran yang dapat ditelusuri' })).toBeVisible();
  expect(failures).toEqual([]);
});
