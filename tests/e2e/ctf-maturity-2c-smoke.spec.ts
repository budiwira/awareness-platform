import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'fs';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/ctf.json', 'utf-8'));

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(String(fixture.password));
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function expectNoPageOverflow(page: Page) {
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

async function expectNoSeriousAxeViolations(page: Page) {
  const results = await new AxeBuilder({ page }).include('main').withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(results.violations.filter(item => ['serious', 'critical'].includes(item.impact ?? ''))).toEqual([]);
}

test.beforeEach(async ({}, testInfo) => {
  test.skip(testInfo.project.name !== 'authenticated', 'CTF maturity smoke runs once on desktop Chromium.');
});

test('learner CTF surfaces remain coherent at 390, 768, and 1440 pixels', async ({ page }) => {
  await login(page, String(fixture.learnerEmail));

  for (const width of [390, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });

    await page.goto('/me/ctf');
    await expect(page.getByRole('heading', { name: 'Security Labs', exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Web Security', exact: true })).toBeVisible();
    await expectNoPageOverflow(page);

    await page.goto(`/me/ctf/${fixture.challengeId}`);
    await expect(page.getByText('Web Security', { exact: true })).toBeVisible();
    await expect(page.getByText(/Versi \d+/)).toHaveCount(0);
    await expectNoPageOverflow(page);

    await page.goto('/me/ctf/events');
    await expect(page.getByRole('heading', { name: 'Event CTF Saya', exact: true })).toBeVisible();
    await expectNoPageOverflow(page);

    await page.goto(`/me/ctf/events/${fixture.scheduledEventId}`);
    await expect(page.getByRole('heading', { name: 'Leaderboard Event', exact: true })).toBeVisible();
    await expect(page.getByRole('navigation', { name: 'Halaman leaderboard Event' })).toBeVisible();
    await expect(page.getByText('Halaman 1 dari 2', { exact: true })).toBeVisible();
    await expectNoPageOverflow(page);
    if (width === 1440) await expectNoSeriousAxeViolations(page);
  }
});

test('leaderboard page navigation recovers from a failed request without leaking private identities', async ({ page }) => {
  await login(page, String(fixture.learnerEmail));
  await page.goto(`/me/ctf/events/${fixture.scheduledEventId}`);

  const endpoint = `**/me/ctf/events/${fixture.scheduledEventId}/leaderboard?page=2`;
  await page.route(endpoint, route => route.abort('failed'));
  await page.getByRole('button', { name: 'Berikutnya' }).click();
  await expect(page.getByRole('alert')).toContainText('Leaderboard belum berhasil dimuat');

  await page.unroute(endpoint);
  await page.getByRole('button', { name: 'Coba lagi' }).click();
  await expect(page.getByText('Halaman 2 dari 2', { exact: true })).toBeVisible();
  await expect(page.getByText('#21', { exact: true })).toBeVisible();
  await expect(page.getByText('Learner Privat', { exact: true })).toHaveCount(0);
});

test('Tenant Admin reporting and Platform challenge recovery surfaces stay distinct', async ({ page }) => {
  await login(page, String(fixture.eventAdminEmail));
  await page.goto(`/tenant/ctf/events/${fixture.scheduledEventId}`);
  await expect(page.getByRole('heading', { name: 'Leaderboard kompetitif Event', exact: true })).toBeVisible();
  await expect(page.getByText('Standing ini terpisah dari roster administratif.')).toBeVisible();
  await expect(page.getByRole('heading', { name: 'CTF Pagination Learner 01', exact: true })).toBeVisible();
  await expect(page.getByRole('cell', { name: 'CTF Pagination Learner 01', exact: true })).toBeVisible();
  await expectNoSeriousAxeViolations(page);
  await page.getByRole('button', { name: 'Berikutnya' }).click();
  await expect(page.getByText('Halaman 2 dari 2', { exact: true })).toBeVisible();

  await login(page, String(fixture.platformAdminEmail));
  for (const width of [390, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/platform/ctf');
    await expect(page.getByRole('heading', { name: 'Kelola challenge tanpa mengubah riwayat' })).toBeVisible();
    await expect(page.getByRole('table')).toBeVisible();
    await expectNoPageOverflow(page);
    if (width === 1440) await expectNoSeriousAxeViolations(page);
  }
});
