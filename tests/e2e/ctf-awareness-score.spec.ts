import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'child_process';
import { readFileSync } from 'fs';

let fixture: Record<string, string | number>;

const e2eEnv = {
  ...process.env,
  APP_ENV: 'e2e',
  DB_DATABASE: 'awareness_e2e',
  DB_OWNER_DATABASE: 'awareness_e2e',
  CTF_FLAG_VERIFICATION_KEY_V1: 'ctf-e2e-verification-key-v1-only-32-bytes',
};

async function login(page: Page, email = String(fixture.learnerEmail)) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(fixture.password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

test.beforeEach(async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'authenticated', 'One deterministic CTF score journey runs in the desktop project.');
  execFileSync('php', ['artisan', 'ctf:e2e-fixture'], { env: e2eEnv, stdio: 'pipe' });
  fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/ctf.json', 'utf-8'));
  await login(page);
});

test('My Score and Awareness leaderboard render the canonical CTF weight projection', async ({ page }) => {
  const consoleErrors: string[] = [];
  const serverErrors: string[] = [];
  page.on('console', message => {
    if (message.type() === 'error') consoleErrors.push(message.text());
  });
  page.on('response', response => {
    if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`);
  });

  await page.goto('/me/ctf');
  const challenge = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'CTF Authoritative E2E' }) });
  await expect(challenge.getByText('Selesai · +5 poin', { exact: true })).toBeVisible();
  await challenge.getByRole('link', { name: 'Lihat ringkasan' }).click();
  await expect(page.getByRole('heading', { name: 'Challenge selesai' })).toBeVisible();
  await expect(page.getByText('5 poin', { exact: true })).toBeVisible();

  await page.goto('/me/score');
  await expect(page.getByRole('heading', { name: 'Evidence pembelajaran Anda', exact: true })).toBeVisible();
  await expect(page.getByRole('region', { name: 'Awareness Score' })).toBeVisible();
  const ctfSignal = page.locator('.card').filter({ hasText: 'CTF Engagement' });
  await expect(ctfSignal.getByText('11', { exact: true })).toBeVisible();

  for (const width of [390, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  }

  await page.emulateMedia({ reducedMotion: 'reduce' });
  for (const theme of ['light', 'dark']) {
    await page.evaluate(value => document.documentElement.setAttribute('data-theme', value), theme);
    const axe = await new AxeBuilder({ page }).include('main').withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(axe.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
  }

  await page.goto('/me/leaderboard');
  await expect(page.getByRole('banner').getByText('Leaderboard', { exact: true })).toBeVisible();
  const currentPosition = page.locator('.card').filter({ hasText: 'Posisi Anda' });
  await expect(currentPosition.getByText('11', { exact: true })).toBeVisible();

  expect(consoleErrors).toEqual([]);
  expect(serverErrors).toEqual([]);
});

test('zero-evidence learner stays unassessed and outside ranked Awareness entries', async ({ page }) => {
  await login(page, String(fixture.leaderboardNoResultEmail));

  await page.goto('/me/score');
  await expect(page.getByRole('status').getByText('Belum Dinilai', { exact: true })).toBeVisible();
  const phishingSignal = page.locator('.card').filter({ hasText: 'Phishing Awareness' });
  await expect(phishingSignal.getByText('Belum Dinilai', { exact: true })).toBeVisible();

  await page.goto('/me/leaderboard');
  const currentStatus = page.locator('.card').filter({ hasText: 'Status Anda' });
  await expect(currentStatus.getByText('Belum Dinilai', { exact: true })).toBeVisible();
  await expect(currentStatus.getByText('Belum ada bukti evaluatif', { exact: true })).toBeVisible();
  await expect(currentStatus.getByText(/^#\d+$/)).toHaveCount(0);
});
