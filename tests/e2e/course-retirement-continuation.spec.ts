import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { mkdirSync, readFileSync } from 'node:fs';
import { runCourseFixtureCommand } from './course-fixture-command';

const artifacts = 'report_artifacts/course-final-qa';
const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/course.json', 'utf8')) as {
  password: string;
  retirementCourseId: number;
  retirementAssignmentId: number;
  retirementItemId: number;
  retirementLearnerEmail: string;
  adminEmail: string;
  retirementPinnedVersionNumber: number;
  retirementCurrentPublishedVersionNumber: number;
};

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(fixture.password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function assertQuality(page: Page) {
  await page.waitForFunction(() => document.getAnimations().every(animation => animation.playState === 'finished'));
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

async function dismissToasts(page: Page) {
  const closeButtons = page.getByRole('button', { name: 'Tutup notifikasi' });
  await expect(closeButtons).toHaveCount(0, { timeout: 5_000 });
}

test('existing learner continues a retired Course to one certificate', async ({ page }) => {
  test.setTimeout(120_000);
  mkdirSync(artifacts, { recursive: true });

  const browserErrors: string[] = [];
  page.on('console', message => { if (message.type() === 'error') browserErrors.push(`console: ${message.text()}`); });
  page.on('pageerror', error => browserErrors.push(`pageerror: ${error.message}`));
  page.on('response', response => {
    if (response.status() >= 500) browserErrors.push(`${response.status()} ${response.url()}`);
  });
  page.on('requestfailed', request => {
    if (request.failure()?.errorText !== 'net::ERR_ABORTED') browserErrors.push(`failed: ${request.url()}`);
  });

  const precondition = JSON.parse(runCourseFixtureCommand('--verify-retirement-precondition')) as {
    assignment_status: string;
    completion_count: number;
    pinned_version: number;
    current_published_version: number;
  };
  expect(precondition).toEqual({
    assignment_status: 'assigned',
    completion_count: 0,
    pinned_version: fixture.retirementPinnedVersionNumber,
    current_published_version: fixture.retirementCurrentPublishedVersionNumber,
  });
  expect(precondition.pinned_version).toBe(1);
  expect(precondition.current_published_version).toBe(2);

  const courseUrl = `/platform/courses/${fixture.retirementCourseId}`;
  await page.goto(courseUrl);
  await expect(page.getByText('Course Retirement Continuation QA v2', { exact: true }).first()).toBeVisible();
  await expect(page.getByRole('button', { name: 'Retire Course' })).toBeVisible();
  await assertQuality(page);
  await page.screenshot({ path: `${artifacts}/01-course-before-retirement.png`, fullPage: true });

  await page.getByRole('button', { name: 'Retire Course' }).click();
  const retirement = page.getByRole('dialog', { name: 'Retire Course secara permanen?' });
  await retirement.getByLabel('Alasan retirement').fill('Konten digantikan, assignment historis tetap dilanjutkan.');
  await retirement.getByRole('button', { name: 'Konfirmasi Retire Course' }).click();
  await page.waitForURL(`**${courseUrl}`);
  await expect(page.getByRole('heading', { name: 'Retired', exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: /unretire|restore|reactivate/i })).toHaveCount(0);
  await expect(page.getByRole('link', { name: /unretire|restore|reactivate/i })).toHaveCount(0);
  await dismissToasts(page);
  await assertQuality(page);
  await page.evaluate(() => window.scrollTo(0, 0));
  await page.screenshot({ path: `${artifacts}/02-course-retired.png` });

  await login(page, fixture.adminEmail);
  await page.goto('/tenant/course-assignments');
  const assignmentRow = page.getByRole('row').filter({ hasText: 'Learner Retirement QA' });
  await expect(assignmentRow).toContainText('Course Retirement Continuation QA');
  await expect(assignmentRow).toContainText(`Versi ${fixture.retirementPinnedVersionNumber}`);
  await expect(assignmentRow).not.toContainText(`Versi ${fixture.retirementCurrentPublishedVersionNumber}`);
  await assignmentRow.getByRole('link', { name: 'Detail' }).click();
  await expect(page).toHaveURL(new RegExp(`/tenant/course-assignments/${fixture.retirementAssignmentId}$`));
  await expect(page.getByRole('heading', { name: 'Course Retirement Continuation QA', exact: true })).toBeVisible();
  await expect(page.getByText(`Learner Retirement QA · Versi ${fixture.retirementPinnedVersionNumber}`, { exact: true })).toBeVisible();
  await expect(page.getByText(`Versi ${fixture.retirementCurrentPublishedVersionNumber}`, { exact: true })).toHaveCount(0);
  await expect(page.getByRole('progressbar', { name: 'Progres materi wajib' })).toHaveAttribute('aria-valuenow', '0');
  await expect(page.getByText('0 / 1', { exact: true })).toBeVisible();
  await expect(page.getByText('0 / 0', { exact: true })).toBeVisible();
  await assertQuality(page);
  await page.screenshot({ path: `${artifacts}/03-tenant-retired-assignment.png`, fullPage: true });

  await login(page, fixture.retirementLearnerEmail);
  await page.goto('/me/courses');
  const courseCard = page.locator('article').filter({ hasText: 'Course Retirement Continuation QA' });
  await expect(courseCard).toBeVisible();
  const continueLink = courseCard.getByRole('link', { name: /Mulai belajar|Lanjutkan belajar/ });
  await expect(continueLink).toHaveAttribute('href', new RegExp(`/me/courses/${fixture.retirementAssignmentId}/continue$`));
  await expect(courseCard.getByText('Akses belajar sedang dijeda. Progres tetap tersimpan.', { exact: true })).toHaveCount(0);
  await assertQuality(page);
  await page.screenshot({ path: `${artifacts}/04-learner-retired-course-continue.png`, fullPage: true });

  if (process.env.COURSE_FIX_C_SCREENSHOTS_ONLY === '1') {
    expect(browserErrors).toEqual([]);

    return;
  }

  await continueLink.click();
  await expect(page).toHaveURL(new RegExp(`/me/courses/${fixture.retirementAssignmentId}/items/${fixture.retirementItemId}$`));
  await expect(page.getByRole('heading', { name: 'Langkah Terakhir', exact: true })).toBeVisible();
  await assertQuality(page);
  await page.screenshot({ path: `${artifacts}/05-learner-final-required-item.png`, fullPage: true });
  const completeArticle = page.getByRole('button', { name: 'Tandai sebagai selesai' });
  const completionResponse = page.waitForResponse(response =>
    response.request().method() === 'POST'
    && response.url().endsWith(`/me/courses/${fixture.retirementAssignmentId}/items/${fixture.retirementItemId}/complete`),
  );
  await completeArticle.click();
  expect([302, 303]).toContain((await completionResponse).status());

  await page.goto(`/me/courses/${fixture.retirementAssignmentId}`);
  await expect(page.getByRole('heading', { name: 'Selamat, Learner Retirement QA' })).toBeVisible();
  await expect(page.getByText('Course selesai', { exact: true }).first()).toBeVisible();
  await expect(page.getByRole('link', { name: 'Lihat sertifikat' })).toBeVisible();
  await dismissToasts(page);
  await assertQuality(page);
  await page.screenshot({ path: `${artifacts}/06-course-completed-after-retirement.png`, fullPage: true });

  await page.getByRole('link', { name: 'Lihat sertifikat' }).click();
  await expect(page.getByRole('heading', { name: 'Sertifikat Penyelesaian' })).toBeVisible();
  const reference = page.locator('.reference');
  await expect(reference).not.toHaveText('');
  const verificationCode = (await reference.textContent())?.trim();
  expect(verificationCode).toBeTruthy();
  await dismissToasts(page);
  await assertQuality(page);
  await page.screenshot({ path: `${artifacts}/07-certificate-after-retirement.png`, fullPage: true });

  await page.reload();
  await expect(page.locator('.reference')).toHaveText(verificationCode ?? '');
  const verification = JSON.parse(runCourseFixtureCommand('--verify-retirement')) as {
    assignment_status: string;
    certificate_count: number;
    verification_code: string;
    pinned_version: number;
    current_published_version: number;
  };
  expect(verification).toEqual({
    assignment_status: 'completed',
    certificate_count: 1,
    verification_code: verificationCode,
    pinned_version: fixture.retirementPinnedVersionNumber,
    current_published_version: fixture.retirementCurrentPublishedVersionNumber,
  });
  expect(browserErrors).toEqual([]);
});
