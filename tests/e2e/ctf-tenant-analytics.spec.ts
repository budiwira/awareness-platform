import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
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

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(fixture.password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

test.beforeEach(async ({}, testInfo) => {
  test.skip(testInfo.project.name !== 'authenticated', 'Matriks CTF Analytics dijalankan deterministik dalam satu project desktop.');
  execFileSync('php', ['artisan', 'ctf:e2e-fixture'], { env: e2eEnv, stdio: 'pipe' });
  fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/ctf.json', 'utf-8'));
});

test('tenant admin opens aggregate CTF Analytics with truthful partial evidence coverage', async ({ page }) => {
  const consoleErrors: string[] = [];
  const serverErrors: string[] = [];
  page.on('console', message => {
    if (message.type() === 'error') consoleErrors.push(message.text());
  });
  page.on('response', response => {
    if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`);
  });

  await login(page, String(fixture.analyticsAdminEmail));
  await page.goto('/tenant/reports');
  const analyticsLink = page.getByRole('link', { name: 'Buka CTF Analytics' });
  await analyticsLink.focus();
  await expect(analyticsLink).toBeFocused();
  await analyticsLink.press('Enter');

  await expect(page).toHaveURL(/\/tenant\/reports\/ctf$/);
  await expect(page.getByRole('heading', { name: 'CTF Analytics', exact: true })).toBeVisible();

  const participation = page.getByRole('region', { name: 'Partisipasi CTF Saat Ini' });
  await expect(participation).toContainText('49');
  await expect(participation).toContainText('6');
  await expect(participation).toContainText('12,24%');

  const historical = page.getByRole('region', { name: 'Aktivitas Historis' });
  await expect(historical).toContainText('25');
  await expect(historical).toContainText('28');
  await expect(historical).toContainText('30.264');

  const performance = page.getByRole('region', { name: 'Evidence Performa' });
  await expect(performance).toContainText('46,67%');
  await expect(performance).toContainText('1,29');
  await expect(performance).toContainText('7 / 28');

  const categories = page.getByRole('region', { name: 'Performa per Kategori' });
  await expect(categories.getByRole('heading', { name: 'Phishing' })).toBeVisible();
  await expect(categories.getByRole('heading', { name: 'Investigation' })).toBeVisible();
  await expect(categories.getByRole('heading', { name: 'Forensics' })).toBeVisible();
  await expect(categories.getByRole('heading', { name: 'Web' })).toBeVisible();
  await expect(categories.getByRole('article').filter({ hasText: 'Phishing' })).toContainText('0%');
  await expect(categories.getByRole('article').filter({ hasText: 'Phishing' })).toContainText('N/A');
  await expect(categories.getByRole('article').filter({ hasText: 'Investigation' })).toContainText('33,33%');
  await expect(categories.getByRole('article').filter({ hasText: 'Investigation' })).toContainText('2,0');

  const hardest = page.getByRole('region', { name: 'Challenge Tersulit' });
  const rankedChallenges = hardest.locator('ol > li');
  await expect(rankedChallenges).toHaveCount(2);
  await expect(rankedChallenges.nth(0)).toContainText('CTF Analytics Browser A');
  await expect(rankedChallenges.nth(0)).toContainText('20%');
  await expect(rankedChallenges.nth(1)).toContainText('CTF Analytics Browser B');
  await expect(hardest).not.toContainText('CTF Analytics Browser C');
  await expect(hardest).toContainText('2 challenge lain berstatus “Sampel belum mencukupi”');
  await expect(page.getByText(/Sebagian hasil historis belum memiliki evidence Attempt lengkap/)).toBeVisible();
  await expect(page.getByText(/ditampilkan sebagai N\/A, bukan nol/)).toBeVisible();
  await expect(page.getByRole('table')).toHaveCount(0);

  for (const width of [390, 768, 1440]) {
    await page.setViewportSize({ width, height: 1000 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  }

  await page.emulateMedia({ reducedMotion: 'reduce' });
  for (const theme of ['light', 'dark']) {
    await page.evaluate(value => document.documentElement.setAttribute('data-theme', value), theme);
    const axe = await new AxeBuilder({ page }).include('main').withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(axe.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
  }

  expect(consoleErrors).toEqual([]);
  expect(serverErrors).toEqual([]);
});

test('tenant analytics renders zero activity as zero participation and unavailable performance as N/A', async ({ page }) => {
  await login(page, String(fixture.analyticsEmptyAdminEmail));
  await page.goto('/tenant/reports/ctf');

  const participation = page.getByRole('region', { name: 'Partisipasi CTF Saat Ini' });
  await expect(participation).toContainText('Learner Memenuhi Syarat');
  await expect(participation).toContainText('1');
  await expect(participation).toContainText('0%');

  const historical = page.getByRole('region', { name: 'Aktivitas Historis' });
  await expect(historical).toContainText('0');

  const performance = page.getByRole('region', { name: 'Evidence Performa' });
  await expect(performance.getByText('N/A', { exact: true })).toHaveCount(2);
  await expect(performance).toContainText('0 / 0');
  await expect(page.getByText('Belum ada hasil challenge historis untuk organisasi ini.')).toBeVisible();
  await expect(page.getByText('Belum ada evidence kategori')).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Belum cukup data', exact: true })).toBeVisible();
});
