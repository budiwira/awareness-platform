import { expect, test, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';

type DemoCredential = {
  tenant: string;
  user_name: string;
  role: string;
  email: string;
  initial_password: string;
};

function isDemoCredential(value: unknown): value is DemoCredential {
  return typeof value === 'object'
    && value !== null
    && 'tenant' in value
    && typeof value.tenant === 'string'
    && 'user_name' in value
    && typeof value.user_name === 'string'
    && 'role' in value
    && typeof value.role === 'string'
    && 'email' in value
    && typeof value.email === 'string'
    && 'initial_password' in value
    && typeof value.initial_password === 'string';
}

function isDemoCredentialList(value: unknown): value is DemoCredential[] {
  return Array.isArray(value) && value.every(isDemoCredential);
}

const credentialsPath = process.env.FLAGSHIP_DEMO_CREDENTIALS_FILE;
if (!credentialsPath) {
  throw new Error('Set FLAGSHIP_DEMO_CREDENTIALS_FILE to the private demo credential handoff.');
}

const parsedCredentials: unknown = JSON.parse(readFileSync(credentialsPath, 'utf8'));
if (!isDemoCredentialList(parsedCredentials)) {
  throw new Error('The private demo credential handoff has an invalid format.');
}
const credentials = parsedCredentials;

async function login(page: Page, email: string) {
  const credential = credentials.find((entry) => entry.email === email);
  if (!credential) {
    throw new Error('The requested demo account is missing from the private credential handoff.');
  }

  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.getByLabel('Password', { exact: true }).fill(credential.initial_password);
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

async function expandNavigationGroup(page: Page, label: string) {
  const group = page.getByRole('button', { name: label, exact: true });
  if ((await group.getAttribute('aria-expanded')) !== 'true') {
    await group.click();
  }
}

test('Andi receives unified entitled learner navigation and untouched primary journeys', async ({ page }) => {
  const failures = captureRuntimeFailures(page);
  await login(page, 'andi.pratama@nusantara.demo.example');
  await revealNavigation(page);

  for (const label of ['Dashboard', 'Pembelajaran Saya', 'Security Labs (CTF)', 'Tabletop']) {
    await expect(page.getByRole('link', { name: label, exact: true }).first()).toBeVisible();
  }

  await page.getByRole('link', { name: 'Pembelajaran Saya', exact: true }).click();
  await expect(page.getByText('Kenali Phishing & Business Email Compromise (BEC)', { exact: true }).first()).toBeVisible();

  await revealNavigation(page);
  await page.getByRole('link', { name: 'Security Labs (CTF)', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Security Labs', exact: true })).toBeVisible();
  await expect(page.getByText('CTF-01 — IDOR: Akses Invoice di Luar Kepemilikan', { exact: true }).first()).toBeVisible();

  await page.getByRole('link', { name: 'Event CTF Saya', exact: true }).click();
  await expect(page.getByText('CTF Portfolio v1.0 — PT Nusantara Digital', { exact: true }).first()).toBeVisible();

  await revealNavigation(page);
  await page.getByRole('link', { name: 'Tabletop', exact: true }).click();
  await expect(page.getByText('Sesi Demo — TTX-01 — Kompromi Akun Finance & Fraud Pembayaran', { exact: true }).first()).toBeVisible();
  expect(failures).toEqual([]);
});

test('Maya receives unified tenant administration and reporting navigation', async ({ page }) => {
  const failures = captureRuntimeFailures(page);
  await login(page, 'maya.santoso@nusantara.demo.example');
  await revealNavigation(page);
  for (const group of ['Pembelajaran', 'Latihan', 'Pengaturan']) {
    await expandNavigationGroup(page, group);
  }

  for (const label of ['Dashboard', 'Pengguna', 'Penugasan Course', 'CTF Events', 'Tabletop', 'Laporan']) {
    await expect(page.getByRole('link', { name: label, exact: true }).first()).toBeVisible();
  }

  await page.getByRole('link', { name: 'CTF Events', exact: true }).click();
  await expect(page.getByText('CTF Portfolio v1.0 — PT Nusantara Digital', { exact: true }).first()).toBeVisible();

  await revealNavigation(page);
  await page.getByRole('link', { name: 'Tabletop', exact: true }).click();
  await expect(page.getByText('TTX-01 — Kompromi Akun Finance & Fraud Pembayaran', { exact: true }).first()).toBeVisible();

  await revealNavigation(page);
  await page.getByRole('link', { name: 'Laporan', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Kinerja pembelajaran yang dapat ditelusuri' })).toBeVisible();
  expect(failures).toEqual([]);
});
