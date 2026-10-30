import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const roles = [
  { name: 'platform', email: 'superadmin@platform.local', path: '/platform/dashboard' },
  { name: 'tenant', email: 'admin@e2e.local', path: '/tenant/dashboard' },
  { name: 'learner', email: 'participant@e2e.local', path: '/me/dashboard' },
];

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.getByLabel('Password', { exact: true }).fill('password');
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function expectOfficialLogo(page: Page, width: number, role: string) {
  await page.setViewportSize({ width, height: 900 });

  let logo = role === 'learner'
    ? page.locator('header').getByRole('img', { name: 'SecurAware' })
    : page.locator('aside').first().getByRole('img', { name: 'SecurAware' });
  if (width < 1024) {
    await page.getByRole('button', { name: 'Buka menu navigasi' }).click();
    logo = page.getByRole('dialog', { name: 'SecurAware' }).getByRole('img', { name: 'SecurAware' });
  }

  await expect(logo).toBeVisible();
  await expect.poll(() => logo.evaluate((image: HTMLImageElement) => image.naturalWidth)).toBe(1112);
  const metrics = await logo.evaluate((image: HTMLImageElement) => ({
    complete: image.complete,
    naturalWidth: image.naturalWidth,
    naturalHeight: image.naturalHeight,
    renderedRatio: image.getBoundingClientRect().width / image.getBoundingClientRect().height,
  }));
  expect(metrics).toMatchObject({
    complete: true,
    naturalWidth: 1112,
    naturalHeight: 162,
  });
  expect(metrics.renderedRatio).toBeCloseTo(1112 / 162, 2);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);

  if (width < 1024) {
    await page.getByRole('button', { name: 'Tutup menu navigasi' }).click();
  }
}

test('official logo is consistent across platform tenant and learner shells', async ({ page }) => {
  test.setTimeout(300_000);
  const browserErrors: string[] = [];
  page.on('pageerror', error => browserErrors.push(`pageerror: ${error.message}`));
  page.on('response', response => {
    if (response.status() >= 500) browserErrors.push(`${response.status()} ${response.url()}`);
  });
  page.on('requestfailed', request => {
    if (request.failure()?.errorText !== 'net::ERR_ABORTED') browserErrors.push(`failed: ${request.url()}`);
  });

  for (const role of roles) {
    if (role.name !== 'platform') await login(page, role.email);
    await page.goto(role.path);

    for (const theme of ['light', 'dark']) {
      await page.evaluate(value => localStorage.setItem('theme', value), theme);
      await page.reload();
      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);

      for (const width of [390, 768, 1440]) {
        await expectOfficialLogo(page, width, role.name);
      }

      const results = await new AxeBuilder({ page })
        .include('img[alt="SecurAware"]')
        .withTags(['wcag2a', 'wcag2aa'])
        .analyze();
      expect(results.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
    }
  }

  expect(browserErrors).toEqual([]);
});
