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
  await page.goto('/me/courses');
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

test('My Learning separates active and recurring completed Course cards across responsive themes', async ({ page }) => {
  test.setTimeout(180_000);
  const health = observeBrowserHealth(page);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await login(page, fixture.dashboardActiveLearnerEmail);

  for (const theme of ['light', 'dark'] as const) {
    await page.evaluate(value => localStorage.setItem('theme', value), theme);
    for (const width of [390, 768, 1440]) {
      if (theme === 'dark' && width === 768) continue;
      await page.setViewportSize({ width, height: 900 });
      await page.reload();
      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      await expect(page.getByRole('heading', { level: 1, name: 'Pembelajaran Saya' })).toBeVisible();
      await expect(page.getByRole('tab', { name: /Aktif/ })).toHaveAttribute('aria-selected', 'true');
      const activeCard = page.locator('article').filter({ hasText: 'Course Keamanan E2E' });
      await expect(activeCard).toHaveCount(1);
      await expect(activeCard.getByText(fixture.dashboardProgramName, { exact: false })).toBeVisible();
      await expect(activeCard.getByText(fixture.dashboardPathName, { exact: false })).toBeVisible();
      await expect(activeCard.getByRole('progressbar')).toHaveAttribute('aria-valuenow', '33');
      await expectHealthy(page);
      await page.screenshot({ path: test.info().outputPath(`my-learning-active-${theme}-${width}.png`), fullPage: true });
    }
  }

  const activeTab = page.getByRole('tab', { name: /Aktif/ });
  await activeTab.focus();
  await activeTab.press('ArrowRight');
  const completedTab = page.getByRole('tab', { name: /Selesai/ });
  await expect(completedTab).toBeFocused();
  await expect(completedTab).toHaveAttribute('aria-selected', 'true');
  await expect(page.locator('article').filter({ hasText: fixture.dashboardRecurringCourseTitle })).toHaveCount(2);
  await expect(page.getByRole('progressbar')).toHaveCount(0);
  await expect(page.getByRole('link', { name: 'Tinjau Course' })).toHaveCount(2);
  await expectHealthy(page);
  await page.screenshot({ path: test.info().outputPath('my-learning-completed-dark-1440.png'), fullPage: true });

  await completedTab.press('ArrowLeft');
  await page.getByLabel('Jenis pembelajaran').selectOption('courses');
  await expect(page.getByRole('heading', { name: 'Path Pembelajaran' })).toHaveCount(0);

  expect(health.consoleErrors).toEqual([]);
  expect(health.pageErrors).toEqual([]);
  expect(health.serverErrors).toEqual([]);
});

test('My Learning renders safe empty, paused, and needs-attention states', async ({ page }) => {
  const health = observeBrowserHealth(page);
  await page.setViewportSize({ width: 390, height: 900 });

  await login(page, fixture.dashboardEmptyLearnerEmail);
  await expect(page.getByRole('heading', { name: 'Anda sudah menyelesaikan semuanya' })).toBeVisible();
  await page.getByRole('tab', { name: /Selesai/ }).click();
  await expect(page.getByRole('heading', { name: 'Belum ada Course selesai' })).toBeVisible();
  await expectHealthy(page);

  await login(page, fixture.dashboardPausedLearnerEmail);
  const pausedCard = page.locator('article').filter({ hasText: 'Dijeda' });
  await expect(pausedCard.getByText('Dijeda', { exact: true })).toBeVisible();
  await expect(pausedCard.getByText(/Akses belajar sedang dijeda\. Progres Anda tetap tersimpan\./)).toBeVisible();
  await expect(pausedCard.getByText(/1 materi selesai dan tersimpan/)).toBeVisible();
  await expect(pausedCard.getByRole('progressbar')).toHaveCount(0);
  await expect(pausedCard.getByRole('link', { name: /Lanjutkan belajar|Mulai belajar/ })).toHaveCount(0);
  await expectHealthy(page);

  await login(page, fixture.dashboardAttentionLearnerEmail);
  const attentionCard = page.locator('article').filter({ hasText: 'Perlu perhatian' });
  await expect(attentionCard.getByText('Perlu perhatian', { exact: true })).toBeVisible();
  await expect(attentionCard.getByRole('link', { name: 'Lihat tindakan diperlukan' })).toBeVisible();
  await expect(page.getByText(/Catatan internal|correct_index|blocked_reason|cancellation_reason/i)).toHaveCount(0);
  await expectHealthy(page);

  expect(health.consoleErrors).toEqual([]);
  expect(health.pageErrors).toEqual([]);
  expect(health.serverErrors).toEqual([]);
});
