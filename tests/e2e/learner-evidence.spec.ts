import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'node:fs';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/course.json', 'utf8'));

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(fixture.password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/me/dashboard');
}

function observeBrowserHealth(page: Page) {
  const consoleErrors: string[] = [];
  const pageErrors: string[] = [];
  const serverErrors: string[] = [];
  page.on('console', message => { if (message.type() === 'error') consoleErrors.push(message.text()); });
  page.on('pageerror', error => pageErrors.push(error.message));
  page.on('response', response => { if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`); });
  return { consoleErrors, pageErrors, serverErrors };
}

async function expectHealthy(page: Page) {
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  const axe = await new AxeBuilder({ page }).include('main').withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(axe.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

async function openLearnerNavigation(page: Page) {
  await page.getByRole('button', { name: 'Buka menu navigasi' }).click();
  return page.getByRole('dialog', { name: 'SecurAware' });
}

test('Certificates preserves recurring evidence with secure access across responsive themes', async ({ page }) => {
  test.setTimeout(180_000);
  const health = observeBrowserHealth(page);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await login(page, fixture.dashboardActiveLearnerEmail);
  await page.goto('/me/certificates');

  for (const theme of ['light', 'dark'] as const) {
    await page.evaluate(value => localStorage.setItem('theme', value), theme);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await page.reload();
      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      await expect(page.getByRole('heading', { level: 1, name: 'Certificates' })).toBeVisible();
      await expect(page.locator('article').filter({ hasText: fixture.dashboardRecurringCourseTitle })).toHaveCount(2);
      await expect(page.locator('.badge').getByText('Diterbitkan', { exact: true })).toHaveCount(2);
      await expect(page.getByRole('link', { name: new RegExp(`Lihat sertifikat ${fixture.dashboardRecurringCourseTitle}`) })).toHaveCount(2);
      await expectHealthy(page);
      await page.screenshot({ path: test.info().outputPath(`certificates-${theme}-${width}.png`), fullPage: true });
    }
  }

  const firstCertificate = page.getByRole('link', { name: new RegExp(`Lihat sertifikat ${fixture.dashboardRecurringCourseTitle}`) }).first();
  await firstCertificate.focus();
  await expect(firstCertificate).toBeFocused();
  await firstCertificate.press('Enter');
  await expect(page.getByRole('heading', { level: 1, name: 'Sertifikat Penyelesaian' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Cetak / Simpan PDF' })).toBeVisible();
  await page.goto('/me/certificates');

  const drawer = await openLearnerNavigation(page);
  await expect(drawer.getByRole('link', { name: 'Sertifikat' })).toHaveAttribute('aria-current', 'page');
  await expect(drawer.getByRole('link', { name: 'Hasil & Progres', exact: true })).toBeVisible();
  await drawer.getByRole('link', { name: 'Hasil & Progres', exact: true }).click();
  await page.waitForURL('**/me/learning-history');
  await page.goBack();
  await page.waitForURL('**/me/certificates');

  await login(page, fixture.dashboardEmptyLearnerEmail);
  await page.goto('/me/certificates');
  await page.setViewportSize({ width: 390, height: 900 });
  await page.evaluate(() => localStorage.setItem('theme', 'light'));
  await page.reload();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
  await expect(page.getByRole('heading', { name: 'Belum ada sertifikat' })).toBeVisible();
  await expectHealthy(page);
  await page.screenshot({ path: test.info().outputPath('certificates-empty-light-390.png'), fullPage: true });

  const denied = await page.context().request.get(`/me/courses/${fixture.dashboardHistoryAssignmentIds[0]}/certificate`);
  expect([403, 404]).toContain(denied.status());

  expect(health.consoleErrors).toEqual([]);
  expect(health.pageErrors).toEqual([]);
  expect(health.serverErrors).toEqual([]);
});

test('Learning History keeps distinct safe cycles and evidence-only states', async ({ page }) => {
  test.setTimeout(180_000);
  const health = observeBrowserHealth(page);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await login(page, fixture.dashboardActiveLearnerEmail);
  await page.goto('/me/learning-history');

  const activeEntry = page.locator('article').filter({ hasText: 'Course Keamanan E2E' });
  await expect(activeEntry).toHaveCount(1);
  await expect(activeEntry.getByText('Sedang dipelajari', { exact: true })).toBeVisible();
  await expect(activeEntry.getByRole('progressbar')).toHaveAttribute('aria-valuenow', '33');
  await expect(activeEntry.getByRole('link', { name: 'Lanjutkan Course' })).toBeVisible();

  for (const theme of ['light', 'dark'] as const) {
    await page.evaluate(value => localStorage.setItem('theme', value), theme);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await page.reload();
      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      await expect(page.getByRole('heading', { level: 1, name: 'Learning History' })).toBeVisible();
      await expect(page.locator('article').filter({ hasText: fixture.dashboardRecurringCourseTitle })).toHaveCount(2);
      await expect(page.getByText('Selesai', { exact: true })).toHaveCount(2);
      await expect(page.getByRole('link', { name: new RegExp(`Lihat sertifikat ${fixture.dashboardRecurringCourseTitle}`) })).toHaveCount(2);
      await expectHealthy(page);
      await page.screenshot({ path: test.info().outputPath(`learning-history-${theme}-${width}.png`), fullPage: true });
    }
  }

  const drawer = await openLearnerNavigation(page);
  await expect(drawer.getByRole('link', { name: 'Hasil & Progres', exact: true })).toHaveAttribute('aria-current', 'page');
  await page.keyboard.press('Escape');

  await login(page, fixture.entitlementHistoryLearnerEmail);
  await page.goto('/me/learning-history');
  await expect(page.getByRole('heading', { name: fixture.reportingCourseTitle })).toHaveCount(2);
  await expect(page.getByText('Selesai', { exact: true })).toHaveCount(2);

  await login(page, fixture.cancelledHistoryLearnerEmail);
  await page.goto('/me/learning-history');
  await expect(page.getByRole('heading', { name: 'Course tersimpan' })).toBeVisible();
  await expect(page.locator('.badge').getByText('Dibatalkan', { exact: true })).toBeVisible();
  await expect(page.getByRole('link', { name: /Lanjutkan|Mulai/ })).toHaveCount(0);

  await login(page, fixture.dashboardAttentionLearnerEmail);
  await page.goto('/me/learning-history');
  await expect(page.getByText('Perlu perhatian', { exact: true })).toBeVisible();
  await expect(page.getByText(/Catatan internal|correct_index|reason|remediation/i)).toHaveCount(0);

  await login(page, fixture.remediationCompletedLearnerEmail);
  await page.goto('/me/learning-history');
  await page.evaluate(() => localStorage.setItem('theme', 'light'));
  await page.reload();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
  await expect(page.getByText('Additional Learning', { exact: true })).toBeVisible();
  await expect(page.getByText(/Catatan internal|correct_index|reason|remediation/i)).toHaveCount(0);
  await expectHealthy(page);
  await page.screenshot({ path: test.info().outputPath('learning-history-additional-light-1440.png'), fullPage: true });

  await login(page, fixture.dashboardEmptyLearnerEmail);
  await page.goto('/me/learning-history');
  await expect(page.getByRole('heading', { name: 'Belum ada aktivitas pembelajaran' })).toBeVisible();
  await expectHealthy(page);

  expect(health.consoleErrors).toEqual([]);
  expect(health.pageErrors).toEqual([]);
  expect(health.serverErrors).toEqual([]);
});
