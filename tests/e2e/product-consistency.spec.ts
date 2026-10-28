import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const password = 'password';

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
