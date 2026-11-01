import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'fs';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/ctf.json', 'utf-8'));

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(fixture.password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

test.beforeEach(async ({}, testInfo) => {
  test.skip(testInfo.project.name !== 'authenticated', 'Matriks leaderboard dijalankan deterministik dalam satu project desktop.');
});

test('learner opens dedicated leaderboard with authoritative Top 20 and own rank outside it', async ({ page }) => {
  const consoleErrors: string[] = [];
  const serverErrors: string[] = [];
  page.on('console', message => {
    if (message.type() === 'error') consoleErrors.push(message.text());
  });
  page.on('response', response => {
    if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`);
  });

  await login(page, String(fixture.leaderboardOutsideEmail));
  await page.goto('/me/ctf');
  const leaderboardLink = page.getByRole('link', { name: 'Lihat Security Lab Leaderboard' });
  await leaderboardLink.focus();
  await expect(leaderboardLink).toBeFocused();
  await leaderboardLink.press('Enter');

  await expect(page).toHaveURL(/\/me\/ctf\/leaderboard$/);
  await expect(page.getByRole('heading', { name: 'Security Lab Leaderboard', exact: true })).toBeVisible();
  await expect(page.getByText('#21', { exact: true })).toBeVisible();
  await expect(page.getByText('5 poin', { exact: true })).toBeVisible();
  await expect(page.getByText('1', { exact: true }).first()).toBeVisible();

  const topRows = page.getByRole('article');
  await expect(topRows).toHaveCount(20);
  await expect(topRows.first()).toContainText('#1');
  await expect(topRows.first()).toContainText('999');
  await expect(topRows.first()).toContainText('1');
  await expect(topRows.filter({ hasText: 'CTF E2E Learner' })).toHaveCount(0);
  await expect(page.getByText(String(fixture.leaderboardForeignName), { exact: true })).toHaveCount(0);
  await expect(page.getByText(Number(fixture.leaderboardForeignPoints).toLocaleString('id-ID'), { exact: true })).toHaveCount(0);
  await expect(page.getByText('Leaderboard kompetitif hanya menampilkan learner yang memilih untuk tampil.', { exact: false })).toBeVisible();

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

test('leaderboard shows distinct no-result and privacy opt-out states', async ({ page }) => {
  await login(page, String(fixture.leaderboardNoResultEmail));
  await page.goto('/me/ctf/leaderboard');
  await expect(page.getByRole('heading', { name: 'Belum berperingkat' })).toBeVisible();
  await expect(page.getByText('0 poin')).toBeVisible();
  await expect(page.getByRole('link', { name: 'Mulai Security Lab' }).first()).toBeVisible();

  await login(page, String(fixture.leaderboardOptOutEmail));
  await page.goto('/me/ctf/leaderboard');
  await expect(page.getByRole('heading', { name: 'Privasi leaderboard aktif' })).toBeVisible();
  await expect(page.getByText('Anda disembunyikan dari leaderboard kompetitif yang dilihat learner lain.', { exact: false })).toBeVisible();
  await expect(page.getByText(/^#\d+$/)).toHaveCount(20);
  await expect(page.getByText('9999', { exact: true })).toHaveCount(0);
  await expect(page.getByRole('link', { name: 'Kelola preferensi profil' })).toBeVisible();
});
