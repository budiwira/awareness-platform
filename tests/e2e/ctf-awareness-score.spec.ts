import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';
import { readFileSync } from 'fs';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/ctf.json', 'utf-8'));

async function login(page: Page) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(fixture.learnerEmail);
  await page.locator('input[type="password"]').fill(fixture.password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

test.beforeEach(async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'authenticated', 'One deterministic CTF score journey runs in the desktop project.');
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
  const input = challenge.getByPlaceholder('FLAG{...}');
  if (await input.count()) {
    await input.fill(fixture.candidate);
    await challenge.getByRole('button', { name: 'Submit', exact: true }).click();
    await expect(challenge.getByText(new RegExp(`Selesai.*\\+${fixture.points} poin`))).toBeVisible();
  }

  await page.goto('/me/score');
  await expect(page.getByRole('banner').getByText('Skor Saya', { exact: true })).toBeVisible();
  const ctfSignal = page.locator('.card').filter({ hasText: 'CTF Engagement' });
  await expect(ctfSignal.getByText('100', { exact: true })).toBeVisible();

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
  await expect(currentPosition.getByText('100', { exact: true })).toBeVisible();

  expect(consoleErrors).toEqual([]);
  expect(serverErrors).toEqual([]);
});
