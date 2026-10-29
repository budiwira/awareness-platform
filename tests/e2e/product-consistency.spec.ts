import { expect, test, type Locator, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'node:fs';

const password = 'password';
const ctfFixture = JSON.parse(readFileSync('tests/e2e/.fixtures/ctf.json', 'utf8'));

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function noOverflow(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

async function noSeriousAxe(page: Page) {
  await page.waitForTimeout(300);
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

async function verifyThemesAndWidths(page: Page) {
  await page.emulateMedia({ reducedMotion: 'reduce' });

  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) {
      const directThemeToggle = page.getByRole('button', { name: 'Ganti tema' });
      if (await directThemeToggle.count()) {
        await directThemeToggle.click();
      } else {
        await page.getByRole('button', { name: 'Buka menu akun' }).click();
        await page.getByRole('menuitem', { name: /Gunakan tema/ }).dispatchEvent('click');
      }
    }
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await noOverflow(page);
      await noSeriousAxe(page);
    }
  }
}

async function expectAccessiblePrimary(action: Locator) {
  await expect(action).toBeVisible();
  await expect(action).toBeEnabled();

  const sampleContrast = () => action.evaluate(element => {
    const parse = (value: string) => (value.match(/[\d.]+/g) ?? []).slice(0, 3).map(Number);
    const luminance = (rgb: number[]) => {
      const channels = rgb.map(channel => {
        const normalized = channel / 255;
        return normalized <= 0.04045 ? normalized / 12.92 : ((normalized + 0.055) / 1.055) ** 2.4;
      });
      return 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
    };
    const style = getComputedStyle(element);
    const foreground = parse(style.color);
    const background = parse(style.backgroundColor);
    const lighter = Math.max(luminance(foreground), luminance(background));
    const darker = Math.min(luminance(foreground), luminance(background));
    return {
      background: style.backgroundColor,
      foreground: style.color,
      ratio: (lighter + 0.05) / (darker + 0.05),
    };
  });

  await expect.poll(async () => (await sampleContrast()).foreground).toBe('rgb(255, 255, 255)');
  await expect.poll(async () => (await sampleContrast()).ratio).toBeGreaterThanOrEqual(4.5);

  await action.hover();
  await expect.poll(async () => (await sampleContrast()).foreground).toBe('rgb(255, 255, 255)');
  await expect.poll(async () => (await sampleContrast()).ratio).toBeGreaterThanOrEqual(4.5);

  await action.focus();
  await expect(action).toBeFocused();
  expect(await action.evaluate(element => {
    const style = getComputedStyle(element);
    return style.outlineStyle !== 'none' && Number.parseFloat(style.outlineWidth) >= 2;
  })).toBe(true);
}

test('semantic primary actions retain accessible contrast across product surfaces', async ({ page }) => {
  test.setTimeout(180_000);
  const browserErrors: string[] = [];
  page.on('console', message => { if (message.type() === 'error') browserErrors.push(`console: ${message.text()}`); });
  page.on('pageerror', error => browserErrors.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) browserErrors.push(`${response.status()} ${response.url()}`); });

  const verifySurface = async (path: string, prepare?: () => Promise<void>) => {
    await page.goto(path);
    for (const theme of ['light', 'dark']) {
      await page.evaluate(value => localStorage.setItem('theme', value), theme);
      await page.reload();
      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      await prepare?.();
      await expectAccessiblePrimary(page.locator('.base-btn--primary:visible, .btn-primary:visible, .action-primary:visible').first());
      const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
      expect(axe.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
      await noOverflow(page);
    }
  };

  await page.context().clearCookies();
  await verifySurface('/');

  await login(page, 'superadmin@platform.local');
  await verifySurface('/platform/users');

  await login(page, 'admin@e2e.local');
  await verifySurface('/tenant/users');

  await login(page, ctfFixture.learnerEmail);
  await verifySurface(
    `/me/ctf/events/${ctfFixture.activeIndividualEventId}/challenges/${ctfFixture.activeIndividualEventChallengeId}`,
    async () => page.getByRole('textbox', { name: 'Flag', exact: true }).fill('FLAG{contrast_check}'),
  );

  expect(browserErrors).toEqual([]);
});

test('Course-first journey preserves explicit legacy compatibility', async ({ page, isMobile }) => {
  test.skip(isMobile, 'The responsive matrix is controlled explicitly in this authenticated journey.');
  test.setTimeout(300_000);
  const browserErrors: string[] = [];
  page.on('pageerror', error => browserErrors.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) browserErrors.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => { if (request.failure()?.errorText !== 'net::ERR_ABORTED') browserErrors.push(`failed: ${request.url()}`); });

  await page.goto('/platform/dashboard');
  const platformNav = page.locator('aside').first();
  await platformNav.getByRole('button', { name: 'Content', exact: true }).click();
  await expect(platformNav.getByRole('link', { name: 'Courses', exact: true })).toBeVisible();
  await expect(platformNav.getByRole('link', { name: 'Training Modules', exact: true })).toHaveCount(0);
  await expect(platformNav.getByRole('link', { name: 'Quizzes', exact: true })).toHaveCount(0);
  await expect(platformNav.getByRole('link', { name: 'Case Studies', exact: true })).toHaveCount(0);
  await verifyThemesAndWidths(page);

  await page.goto('/platform/courses');
  await verifyThemesAndWidths(page);

  await page.goto('/platform/packages');
  const proPackage = page.locator('.card').filter({ has: page.getByRole('heading', { name: 'Pro', exact: true }) });
  await expect(proPackage.getByText('Course Keamanan E2E', { exact: true })).toBeVisible();
  await expect(proPackage.getByText(/^Training legacy \(/)).toBeVisible();
  await expect(proPackage.locator('details')).not.toHaveAttribute('open', '');
  await verifyThemesAndWidths(page);

  await page.goto('/platform/tenants');
  await verifyThemesAndWidths(page);
  await page.getByRole('link', { name: 'Kelola akses E2E Test Tenant' }).click();
  await expect(page.getByRole('heading', { name: 'Akses fitur', exact: true })).toBeVisible();
  await expect(page.getByText('Kontrol Course tidak tersedia di halaman ini.', { exact: false })).toBeVisible();
  const legacyAccess = page.locator('details').filter({ hasText: 'Kontrol Training legacy' });
  await expect(legacyAccess).not.toHaveAttribute('open', '');
  await legacyAccess.getByText('Kontrol Training legacy', { exact: true }).click();
  await expect(legacyAccess.getByText('Ini tidak memberikan akses Course.', { exact: false })).toBeVisible();
  await verifyThemesAndWidths(page);

  await login(page, 'admin@e2e.local');
  await page.goto('/tenant/dashboard');
  await verifyThemesAndWidths(page);
  await page.goto('/tenant/users');
  await verifyThemesAndWidths(page);
  await page.goto('/tenant/course-assignments');
  const tenantNav = page.locator('aside').first();
  await expect(tenantNav.getByRole('link', { name: 'Penugasan Course', exact: true })).toBeVisible();
  await expect(tenantNav.getByRole('link', { name: 'Training Legacy', exact: true })).toBeVisible();
  await expect(tenantNav.getByRole('link', { name: 'Penugasan Pelatihan', exact: true })).toHaveCount(0);

  const assignTrigger = page.getByRole('button', { name: 'Tugaskan Course' });
  await assignTrigger.click();
  const dialog = page.getByRole('dialog', { name: 'Tugaskan Course' });
  await dialog.getByLabel('Learner aktif').selectOption({ label: 'E2E Participant — participant@e2e.local' });
  await dialog.getByLabel('Course yang tersedia').selectOption({ label: 'Course Keamanan E2E — v1' });
  await page.route('**/tenant/course-assignments', async route => {
    if (route.request().method() === 'POST') {
      await new Promise(resolve => setTimeout(resolve, 300));
    }
    await route.continue();
  });
  const submit = dialog.getByRole('button', { name: 'Tugaskan Course', exact: true });
  await submit.click({ noWaitAfter: true });
  await expect(dialog.getByRole('button', { name: 'Menugaskan…', exact: true })).toBeDisabled();
  await expect(dialog).not.toBeVisible();
  await expect(page.getByText('Course berhasil ditugaskan.', { exact: true })).toBeVisible();
  await expect(page.getByRole('cell', { name: 'E2E Participant' })).toBeVisible();
  await page.unroute('**/tenant/course-assignments');
  await verifyThemesAndWidths(page);

  await page.goto('/tenant/course-assignments/needs-attention');
  await verifyThemesAndWidths(page);
  await page.goto('/tenant/course-assignments');

  await assignTrigger.click();
  await dialog.getByLabel('Learner aktif').selectOption({ label: 'E2E Participant — participant@e2e.local' });
  await dialog.getByLabel('Course yang tersedia').selectOption({ label: 'Course Keamanan E2E — v1' });
  await dialog.getByRole('button', { name: 'Tugaskan Course', exact: true }).click();
  await expect(dialog.locator('#assign-course-error')).toContainText('Learner masih memiliki penugasan aktif untuk Course ini.');
  await expect(dialog).toBeVisible();

  await login(page, 'participant@e2e.local');
  await page.goto('/me/dashboard');
  await verifyThemesAndWidths(page);
  await page.goto('/me/courses');
  await page.getByRole('button', { name: 'Buka menu navigasi' }).click();
  const learnerNav = page.getByRole('dialog', { name: 'SecurAware' });
  await expect(learnerNav.getByRole('link', { name: 'Pembelajaran Saya', exact: true })).toBeVisible();
  await expect(learnerNav.getByRole('link', { name: 'Training Legacy', exact: true })).toBeVisible();
  await learnerNav.getByRole('button', { name: 'Tutup menu navigasi' }).click();
  await expect(page.locator('article').filter({ hasText: 'Course Keamanan E2E' })).toBeVisible();
  await verifyThemesAndWidths(page);

  expect(browserErrors).toEqual([]);
});
