import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'node:fs';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/course.json', 'utf8'));

test.beforeEach(async ({ page }) => {
  await page.route('https://fonts.bunny.net/**', route => route.fulfill({ status: 200, contentType: 'text/css', body: '' }));
});

function collectBrowserErrors(page: Page) {
  const errors: string[] = [];
  page.on('console', message => { if (message.type() === 'error') errors.push(`console: ${message.text()}`); });
  page.on('pageerror', error => errors.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) errors.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => { if (request.failure()?.errorText !== 'net::ERR_ABORTED') errors.push(`failed: ${request.url()}`); });
  return errors;
}

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(fixture.password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function expectNoSeriousAxe(page: Page) {
  const result = await new AxeBuilder({ page }).include('main').withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

async function expectNoOverflow(page: Page) {
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

test('Tenant Admin reviews, assigns, inspects, and cancels an immutable Path snapshot', async ({ page }) => {
  test.setTimeout(180_000);
  const browserErrors = collectBrowserErrors(page);

  await login(page, fixture.adminEmail);
  await page.goto('/tenant/course-assignments');
  const pathArea = page.getByRole('link', { name: 'Kelola Learning Path' });
  await pathArea.focus();
  await expect(pathArea).toBeFocused();
  await pathArea.press('Enter');
  await expect(page.getByRole('heading', { name: 'Penugasan Learning Path', exact: true })).toBeVisible();
  for (const width of [390, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    await expectNoOverflow(page);
  }

  await page.getByRole('button', { name: 'Tugaskan Path' }).click();
  const dialog = page.getByRole('dialog');
  await dialog.getByLabel('1. Learner').selectOption({ label: `Learner Path Baru E2 — ${fixture.pathFreshLearnerEmail}` });
  await dialog.getByLabel('2. Learning Path aktif').selectOption({ label: `${fixture.pathCatalogueName} (path-assignment-e2e)` });
  await dialog.getByLabel('3. Kebijakan penyelesaian').selectOption('accept_existing_completion');
  await dialog.getByRole('button', { name: '4. Tinjau snapshot' }).click();

  const review = dialog.getByRole('region', { name: 'Review snapshot' });
  await expect(review.getByRole('heading', { name: `5. Konfirmasi ${fixture.pathCatalogueName}` })).toBeVisible();
  await expect(review.getByText('Recurring Awareness E2E')).toBeVisible();
  await expect(review.getByText('Course Keamanan E2E')).toBeVisible();
  await expect(review.getByText('Wajib', { exact: true })).toHaveCount(1);
  await expect(review.getByText('Opsional', { exact: true })).toHaveCount(1);
  await expect(review.getByText(/Akan membuat penugasan Course baru/)).toHaveCount(2);
  await expectNoSeriousAxe(page);

  await dialog.getByRole('button', { name: 'Tugaskan dengan snapshot ini' }).click();
  await expect(page).toHaveURL(/\/tenant\/learning-path-assignments\/\d+$/);
  await expect(page.getByRole('heading', { name: fixture.pathCatalogueName })).toBeVisible();
  await expect(page.getByText('0/1 wajib')).toBeVisible();
  const snapshot = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Snapshot Course' }) });
  await expect(snapshot.getByRole('link', { name: 'Course', exact: true })).toHaveCount(2);

  await page.getByRole('button', { name: 'Batalkan Path' }).click();
  const cancelDialog = page.getByRole('dialog');
  const reason = cancelDialog.getByLabel('Alasan pembatalan');
  await expect(reason).toHaveAttribute('required', '');
  await reason.fill('Perubahan kebutuhan organisasi untuk validasi E2.');
  await cancelDialog.getByRole('button', { name: 'Konfirmasi pembatalan' }).click();
  await expect(page.getByText('Dibatalkan', { exact: true })).toBeVisible();
  await expect(snapshot.getByRole('link', { name: 'Course', exact: true })).toHaveCount(2);
  await expect(page.getByText('Belum selesai', { exact: true })).toHaveCount(2);
  expect(browserErrors).toEqual([]);
});

test('Learner Path experience preserves history, fresh policy, Continue, and safe blocked wording', async ({ page }) => {
  test.setTimeout(180_000);
  const browserErrors = collectBrowserErrors(page);

  await login(page, fixture.pathHistoricalLearnerEmail);
  await page.goto('/me/courses');
  await page.getByRole('tab', { name: /Selesai/ }).click();
  await expect(page.getByRole('heading', { name: 'Path Pembelajaran' })).toBeVisible();
  const historical = page.getByRole('link', { name: `Lihat Path ${fixture.pathSnapshotName}` });
  await expect(historical).toBeVisible();
  await expect(page.getByText(fixture.pathCatalogueName)).toHaveCount(0);
  await historical.click();
  await expect(page.getByRole('heading', { name: fixture.pathSnapshotName })).toBeVisible();
  await expect(page.getByText('1/1 Course wajib')).toBeVisible();
  await expect(page.getByText('Selesai', { exact: true })).toHaveCount(2);
  await expect(page.getByText('Tersedia', { exact: true })).toHaveCount(1);
  await expect(page.getByRole('link', { name: 'Lanjutkan Path' })).toHaveCount(0);

  await login(page, fixture.pathRequireFreshLearnerEmail);
  await page.goto('/me/courses');
  await page.getByRole('link', { name: 'Lihat Path' }).click();
  await expect(page.getByRole('heading', { name: fixture.pathSnapshotName })).toBeVisible();
  await expect(page.getByText('0/1 Course wajib')).toBeVisible();
  const continuePath = page.getByRole('link', { name: 'Lanjutkan Path' });
  await continuePath.focus();
  await expect(continuePath).toBeFocused();
  await continuePath.press('Enter');
  await expect(page).toHaveURL(/\/me\/courses\/\d+/);
  await expect(page.getByText('Recurring Awareness E2E', { exact: true }).first()).toBeVisible();

  await login(page, fixture.pathBlockedLearnerEmail);
  await page.goto(`/me/learning-paths/${fixture.pathBlockedAssignmentId}`);
  await expect(page.getByText('Tinjau pembelajaran', { exact: true })).toHaveCount(1);
  await expect(page.getByText('Sebagian perjalanan belum tersedia', { exact: true })).toBeVisible();
  await expect(page.getByText(/Course wajib pada Path ini belum dapat dilanjutkan/)).toBeVisible();
  await expect(page.getByRole('link', { name: 'Lanjutkan Path' })).toHaveCount(0);
  await expect(page.getByText(/version_conflict|CourseAssignment|exception/i)).toHaveCount(0);
  expect(browserErrors).toEqual([]);
});

test('Learner Path UI is responsive, themed, reduced-motion safe, and axe clean', async ({ page }) => {
  test.setTimeout(180_000);
  const browserErrors = collectBrowserErrors(page);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await login(page, fixture.pathRequireFreshLearnerEmail);
  await page.goto(`/me/learning-paths/${fixture.pathRequireFreshAssignmentId}`);

  for (const theme of ['light', 'dark']) {
    await page.evaluate(value => localStorage.setItem('theme', value), theme);
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expectNoOverflow(page);
      await expect(page.getByRole('link', { name: 'Lanjutkan Path' })).toBeVisible();
      await page.screenshot({ path: test.info().outputPath(`learner-path-${theme}-${width}.png`), fullPage: true });
    }
    await expectNoSeriousAxe(page);
  }

  expect(browserErrors).toEqual([]);
});
