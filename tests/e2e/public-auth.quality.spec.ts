import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { mkdirSync } from 'node:fs';

const viewports = [
  { name: 'mobile', width: 390, height: 844 },
  { name: 'tablet', width: 768, height: 1024 },
  { name: 'desktop', width: 1440, height: 1000 },
];

const screenshotDir = 'test-results/public-auth-qa';
const waitForEntrance = async (page: Page) => expect(page.locator('.fade-in')).toHaveCSS('opacity', '1');
const expectOfficialLogo = async (page: Page) => {
  const logo = page.getByRole('img', { name: 'SecurAware' }).first();
  await expect(logo).toBeVisible();
  await expect.poll(() => logo.evaluate((image: HTMLImageElement) => image.naturalWidth)).toBe(1112);
  const metrics = await logo.evaluate((image: HTMLImageElement) => ({
    complete: image.complete,
    naturalWidth: image.naturalWidth,
    naturalHeight: image.naturalHeight,
    renderedRatio: image.getBoundingClientRect().width / image.getBoundingClientRect().height,
  }));
  expect(metrics).toMatchObject({ complete: true, naturalWidth: 1112, naturalHeight: 162 });
  expect(metrics.renderedRatio).toBeCloseTo(1112 / 162, 2);
};
const expectCenteredProcessHeading = async (page: Page, expectedColumns: number) => {
  const section = page.locator('#how-it-works');
  const heading = section.locator('.section-heading');
  const shellBox = await section.locator('.shell').boundingBox();

  await expect(heading).toHaveClass(/\bcentered\b/);
  await expect(heading).toHaveCSS('text-align', 'center');
  await expect(heading.locator('.section-kicker')).toHaveText('Process');
  await expect(heading.locator('.section-kicker')).toHaveCSS('text-transform', 'uppercase');
  expect(shellBox).not.toBeNull();

  for (const element of [
    heading.locator('.section-kicker'),
    heading.getByRole('heading', { level: 2, name: 'How It Works' }),
    heading.getByText('Build awareness and readiness in four clear steps.'),
  ]) {
    const box = await element.boundingBox();
    expect(box).not.toBeNull();
    expect(Math.abs((box!.x + box!.width / 2) - (shellBox!.x + shellBox!.width / 2))).toBeLessThanOrEqual(1);
  }

  const columns = await section.locator('.process-grid').evaluate(element =>
    getComputedStyle(element).gridTemplateColumns.split(' ').filter(Boolean).length,
  );
  expect(columns).toBe(expectedColumns);
};
const login = async (page: Page) => {
  await page.goto('/login');
  await page.getByLabel('Work Email').fill('admin@e2e.local');
  await page.locator('input[type="password"]').fill('password');
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
};

test.use({ storageState: { cookies: [], origins: [] } });
test.beforeAll(() => mkdirSync(screenshotDir, { recursive: true }));

for (const viewport of viewports) {
  test(`landing and auth are responsive at ${viewport.width}px`, async ({ page }) => {
    const consoleErrors: string[] = [];
    const serverErrors: string[] = [];
    page.on('console', message => {
      if (message.type() === 'error') consoleErrors.push(message.text());
    });
    page.on('response', response => {
      if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`);
    });

    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    await page.goto('/');
    await expect(page.getByRole('heading', { level: 1, name: /Transforming Human Awareness/ })).toBeVisible();
    await expectOfficialLogo(page);
    await waitForEntrance(page);
    await expect(page.getByRole('link', { name: 'Get Started' }).first()).toHaveAttribute('href', '/login?view=signup');
    await expect(page.locator('body')).toHaveCSS('overflow-x', 'visible');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await expectCenteredProcessHeading(page, viewport.width === 1440 ? 4 : viewport.width === 768 ? 2 : 1);
    await page.screenshot({ path: `${screenshotDir}/landing-${viewport.name}-${viewport.width}.png`, fullPage: true });

    await page.goto('/login');
    await expect(page.getByRole('heading', { name: 'Welcome back to SecurAware' })).toBeVisible();
    await expectOfficialLogo(page);
    await waitForEntrance(page);
    await expect(page.getByLabel('Work Email')).toHaveAttribute('autocomplete', 'username');
    await expect(page.getByLabel('Password', { exact: true })).toHaveAttribute('autocomplete', 'current-password');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await page.screenshot({ path: `${screenshotDir}/signin-${viewport.name}-${viewport.width}.png`, fullPage: true });

    await page.getByRole('tab', { name: 'Sign Up' }).click();
    await expect(page).toHaveURL(/view=signup/);
    await expect(page.getByRole('heading', { name: 'Start your free trial' })).toBeVisible();
    await waitForEntrance(page);
    await expect(page.getByText('No credit card required.')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await page.screenshot({ path: `${screenshotDir}/signup-${viewport.name}-${viewport.width}.png`, fullPage: true });

    expect(consoleErrors).toEqual([]);
    expect(serverErrors).toEqual([]);
  });
}

for (const viewport of viewports) {
  test(`dark landing and auth are responsive at ${viewport.width}px`, async ({ page }) => {
    const consoleErrors: string[] = [];
    const serverErrors: string[] = [];
    page.on('console', message => {
      if (message.type() === 'error') consoleErrors.push(message.text());
    });
    page.on('response', response => {
      if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`);
    });
    await page.addInitScript(() => localStorage.setItem('theme', 'dark'));
    await page.setViewportSize({ width: viewport.width, height: viewport.height });

    await page.goto('/');
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await expect(page.getByRole('button', { name: 'Switch to light theme' })).toBeVisible();
    await expect(page.locator('.public-page')).toHaveCSS('background-color', 'rgb(15, 20, 32)');
    await expectOfficialLogo(page);
    await waitForEntrance(page);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await page.screenshot({ path: `${screenshotDir}/landing-dark-${viewport.name}-${viewport.width}.png`, fullPage: true });

    await page.goto('/login');
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await expect(page.locator('.auth-card')).toHaveCSS('background-color', 'rgb(23, 30, 44)');
    await expectOfficialLogo(page);
    await waitForEntrance(page);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await page.screenshot({ path: `${screenshotDir}/signin-dark-${viewport.name}-${viewport.width}.png`, fullPage: true });

    await page.goto('/login?view=signup');
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await waitForEntrance(page);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await page.screenshot({ path: `${screenshotDir}/signup-dark-${viewport.name}-${viewport.width}.png`, fullPage: true });

    expect(consoleErrors).toEqual([]);
    expect(serverErrors).toEqual([]);
  });
}

test('public navigation, theme, keyboard focus, and signup validation work', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 });
  await page.goto('/');

  const navShell = await page.locator('.nav-shell').boundingBox();
  const desktopNav = await page.locator('.desktop-nav').boundingBox();
  const themeControl = await page.getByRole('button', { name: /Switch to dark theme/ }).boundingBox();
  const signIn = await page.getByRole('link', { name: 'Sign In', exact: true }).first().boundingBox();
  expect(navShell).not.toBeNull();
  expect(desktopNav).not.toBeNull();
  expect(themeControl).not.toBeNull();
  expect(signIn).not.toBeNull();
  expect(Math.abs((desktopNav!.x + desktopNav!.width / 2) - (navShell!.x + navShell!.width / 2))).toBeLessThanOrEqual(1);
  expect(themeControl!.x + themeControl!.width).toBeLessThanOrEqual(signIn!.x);

  const primaryAction = page.getByRole('link', { name: 'Get Started', exact: true }).first();
  await expect(primaryAction).toHaveCSS('background-color', 'rgb(18, 100, 232)');
  await expect(primaryAction).toHaveCSS('color', 'rgb(255, 255, 255)');

  for (const [name, id] of [['Features', 'features'], ['How it works', 'how-it-works'], ['Pricing', 'plans'], ['Security', 'security']] as const) {
    await page.getByRole('link', { name, exact: true }).first().click();
    await expect(page.locator(`#${id}`)).toBeInViewport();
  }

  const themeButton = page.getByRole('button', { name: /Switch to dark theme/ });
  await themeButton.focus();
  await expect(themeButton).toBeFocused();
  await themeButton.click();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  await page.reload();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  await page.setViewportSize({ width: 768, height: 1024 });
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);

  await page.goto('/login?view=signup');
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  await page.getByLabel('Full Name').fill('Preview User');
  await page.getByLabel('Work Email').fill('preview@example.test');
  await page.getByLabel('Password', { exact: true }).fill('not-submitted-password');
  await page.getByLabel('Confirm Password').fill('different-password');
  await page.getByRole('button', { name: 'Create Account & Start Free Trial' }).click();
  await expect(page.getByText('Konfirmasi kata sandi tidak cocok.')).toBeVisible();
  await expect(page).toHaveURL(/\/login\?view=signup/);

  await page.getByRole('tab', { name: 'Sign In' }).focus();
  await page.keyboard.press('ArrowRight');
  await expect(page.getByRole('tab', { name: 'Sign Up' })).toBeFocused();
});

test('landing mobile navigation closes with Escape and restores focus', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/');

  const menuButton = page.getByRole('button', { name: 'Toggle navigation' });
  await menuButton.click();
  await expect(menuButton).toHaveAttribute('aria-expanded', 'true');
  await expect(page.getByRole('navigation', { name: 'Mobile navigation' })).toBeVisible();

  await page.keyboard.press('Escape');
  await expect(menuButton).toHaveAttribute('aria-expanded', 'false');
  await expect(menuButton).toBeFocused();
});

test('authenticated landing routes primary actions to Dashboard', async ({ page }) => {
  await login(page);
  await page.goto('/');

  const accountActions = page.getByRole('link', { name: 'Dashboard', exact: true });
  await expect(accountActions).toHaveCount(3);
  for (const action of await accountActions.all()) await expect(action).toHaveAttribute('href', '/dashboard');
  const primaryActions = page.getByRole('link', { name: 'Open Dashboard', exact: true });
  await expect(primaryActions).toHaveCount(6);
  for (const action of await primaryActions.all()) await expect(action).toHaveAttribute('href', '/dashboard');
});

test('successful signup reaches the verification-next state', async ({ page }) => {
  const email = `public-trial-${Date.now()}@example.test`;

  await page.goto('/login?view=signup');
  await page.getByLabel('Full Name').fill('Public Trial QA');
  await page.getByLabel('Work Email').fill(email);
  await page.getByLabel('Password', { exact: true }).fill('Browser-Secure-Password-123');
  await page.getByLabel('Confirm Password').fill('Browser-Secure-Password-123');
  await page.getByRole('button', { name: 'Create Account & Start Free Trial' }).click();

  await expect(page).toHaveURL(/\/verify-email/, { timeout: 15_000 });
  await page.getByRole('button', { name: 'Kirim ulang email verifikasi' }).click();
  await expect(page.getByRole('status')).toContainText('Tautan verifikasi baru');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
  await page.getByRole('button', { name: 'Keluar dari akun' }).click();
  await expect(page).toHaveURL('/');
});

test('landing and authentication have no serious accessibility violations in light and dark themes', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 });
  await page.emulateMedia({ reducedMotion: 'reduce' });

  for (const theme of ['light', 'dark']) {
    await page.goto('/');
    await page.evaluate(value => localStorage.setItem('theme', value), theme);
    for (const url of ['/', '/login', '/login?view=signup']) {
      await page.goto(url);
      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      const results = await new AxeBuilder({ page }).analyze();
      expect(results.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
    }
  }
});
