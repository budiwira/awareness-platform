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

test.beforeEach(async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'authenticated', 'One deterministic mutable CTF journey runs in the desktop project.');
  await login(page, String(fixture.secondLearnerEmail));
});

test('canonical HMAC learner journey reconciles incorrect, solved, refresh, accessibility, and responsive state', async ({ page }) => {
  const consoleErrors: string[] = [];
  const serverErrors: string[] = [];
  page.on('console', message => {
    if (message.type() === 'error') consoleErrors.push(message.text());
  });
  page.on('response', response => {
    if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`);
  });

  await page.goto('/me/ctf');
  await expect(page.getByRole('heading', { name: 'CTF Authoritative E2E' })).toBeVisible();

  for (const width of [390, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  }

  await page.getByRole('article').filter({ hasText: 'CTF Authoritative E2E' }).getByRole('link', { name: 'Buka challenge' }).click();
  await expect(page).toHaveURL(new RegExp(`/me/ctf/${fixture.challengeId}$`));
  await expect(page.getByRole('heading', { name: 'Hint' })).toBeVisible();
  for (const width of [390, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  }
  await expect(page.getByText('Periksa sumber dan konteks challenge.')).toHaveCount(0);
  await expect(page.getByText('Bandingkan pola input dengan format flag.')).toHaveCount(0);

  await page.getByRole('button', { name: 'Buka hint' }).click();
  await expect(page.getByText('Periksa sumber dan konteks challenge.')).toBeVisible();
  await expect(page.getByText('Buka hint sebelumnya terlebih dahulu.')).toHaveCount(0);

  const input = page.getByPlaceholder('FLAG{...}');
  await input.fill('FLAG{incorrect_e2e}');
  await page.getByRole('button', { name: 'Kirim flag', exact: true }).click();
  await expect(page.getByRole('alert')).toContainText('Flag salah');
  await expect(input).toHaveAttribute('aria-invalid', 'true');

  await page.getByRole('button', { name: 'Buka hint' }).click();
  await expect(page.getByText('Bandingkan pola input dengan format flag.')).toBeVisible();

  await input.fill(fixture.candidate);
  await page.getByRole('button', { name: 'Kirim flag', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Challenge selesai' })).toBeVisible();
  await expect(page.getByText(`${fixture.points} poin`, { exact: true })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Review pembelajaran' })).toBeVisible();
  await expect(page.getByText('Flag yang benar diverifikasi oleh server.')).toBeVisible();
  await expect(page.getByPlaceholder('FLAG{...}')).toHaveCount(0);

  await page.reload();
  await expect(page.getByRole('heading', { name: 'Challenge selesai' })).toBeVisible();
  await expect(page.getByText('Flag yang benar diverifikasi oleh server.')).toBeVisible();
  await expect(page.getByPlaceholder('FLAG{...}')).toHaveCount(0);

  await page.emulateMedia({ reducedMotion: 'reduce' });
  for (const theme of ['light', 'dark']) {
    await page.evaluate(value => document.documentElement.setAttribute('data-theme', value), theme);
    const axe = await new AxeBuilder({ page }).include('main').withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(axe.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
  }

  expect(consoleErrors).toEqual([]);
  expect(serverErrors).toEqual([]);
});
