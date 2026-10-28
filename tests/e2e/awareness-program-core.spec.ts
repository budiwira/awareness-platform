import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/course.json', 'utf8'));

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill('password');
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL(/dashboard/);
}

function localDateTime(days: number) {
  const date = new Date(Date.now() + days * 86_400_000);
  const local = new Date(date.getTime() - date.getTimezoneOffset() * 60_000);
  return local.toISOString().slice(0, 16);
}

async function assertAxe(page: Page) {
  const result = await new AxeBuilder({ page }).include('main').withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter((violation) => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

test('Tenant Admin targets, freezes and activates an Awareness Program safely', async ({ page }) => {
  test.setTimeout(180_000);
  const consoleErrors: string[] = [];
  const pageErrors: string[] = [];
  const serverErrors: string[] = [];
  page.on('console', (message) => { if (message.type() === 'error') consoleErrors.push(message.text()); });
  page.on('pageerror', (error) => pageErrors.push(error.message));
  page.on('response', (response) => { if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`); });

  await login(page, 'admin@e2e.local');
  await page.goto('/tenant/awareness-programs');
  await expect(page.getByRole('heading', { name: 'Awareness Program', exact: true })).toBeVisible();
  await page.getByRole('link', { name: 'Buat Program' }).first().click();

  await page.getByLabel('Nama Program').fill('Program Kesadaran Browser C2');
  await page.getByLabel(/Deskripsi/).fill('Target Finance dan HR dengan cohort serta aktivasi yang dapat diaudit.');
  await page.getByRole('button', { name: 'Lanjut' }).click();
  await expect(page.getByText('Siapa yang harus mengikuti pelatihan ini?', { exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Semua learner', exact: false })).toContainText('learner memenuhi syarat');
  await page.getByRole('button', { name: 'Organizational Unit tertentu', exact: false }).click();
  await page.getByLabel('Cari Unit organisasi').fill('Program E2E');
  await page.locator('.unit-choice').filter({ hasText: 'Finance Program E2E' }).click();
  await page.locator('.unit-choice').filter({ hasText: 'HR Program E2E' }).click();
  await expect(page.getByText('Total').locator('..')).toContainText('3');
  await page.getByRole('button', { name: 'Lanjut' }).click();

  const courseChoice = page.locator('.program-choice').filter({ hasText: 'Course Keamanan E2E' });
  await expect(courseChoice).toHaveCount(1);
  await courseChoice.click();
  await page.getByRole('button', { name: 'Lanjut' }).click();
  await page.getByLabel('Mulai').fill(localDateTime(1));
  await page.getByLabel('Jatuh tempo').fill(localDateTime(14));
  await page.getByRole('button', { name: 'Lanjut' }).click();
  await expect(page.getByRole('heading', { name: 'Tinjau Program' })).toBeVisible();
  await expect(page.getByText('3 eligible learner')).toBeVisible();
  await expect(page.getByText('Courses').locator('..')).toContainText('1');
  await expect(page.getByText('Kebijakan penyelesaian', { exact: true }).locator('..')).toContainText('Terima penyelesaian yang ada');
  await page.getByRole('button', { name: 'Simpan Draft' }).click();
  await expect(page).toHaveURL(/\/tenant\/awareness-programs\/\d+$/);
  const programUrl = page.url();
  const programId = Number(programUrl.split('/').pop());

  await page.getByRole('button', { name: 'Tinjau dan jadwalkan' }).click();
  await expect(page.getByRole('heading', { name: 'Jadwalkan Awareness Program?' })).toBeVisible();
  const scheduleResponse = page.waitForResponse((response) => response.url().endsWith(`/tenant/awareness-programs/${programId}/schedule`) && response.request().method() === 'POST');
  await page.getByRole('button', { name: 'Jadwalkan Program' }).click();
  expect((await scheduleResponse).status()).toBeLessThan(400);
  await page.waitForLoadState('networkidle');
  await expect(page.getByRole('heading', { name: 'Konfigurasi dan cohort terkunci' })).toBeVisible();
  await expect(page.getByText('Finance Program E2E, HR Program E2E')).toBeVisible();
  await expect(page.getByText('Participants').locator('..').first()).toContainText('3');
  const cohort = page.getByRole('heading', { name: 'Cohort participant' }).locator('..');
  await expect(cohort).toContainText('Finance Program E2E');
  await expect(cohort).toContainText('HR Program E2E');

  await page.goto('/tenant/organization');
  await page.getByRole('button', { name: /Members/ }).click();
  const memberRow = page.getByRole('row').filter({ hasText: 'E2E Course Learner' });
  await memberRow.getByRole('button', { name: 'Ubah Unit' }).click();
  const membershipDialog = page.getByRole('dialog', { name: 'Tetapkan Unit' });
  await membershipDialog.getByText('HR Program E2E', { exact: true }).click();
  await membershipDialog.getByRole('button', { name: 'Simpan Keanggotaan' }).click();
  await expect(memberRow.getByText('HR Program E2E')).toBeVisible();

  await page.goto(programUrl);
  await expect(cohort).toContainText('Finance Program E2E');
  await expect(cohort).toContainText('2');
  await expect(cohort).toContainText('HR Program E2E');
  await expect(cohort).toContainText('1');

  await page.goto('/tenant/learning-path-assignments');
  await page.getByRole('button', { name: 'Tugaskan Path' }).click();
  const pathDialog = page.getByRole('dialog');
  await pathDialog.getByLabel('1. Learner').selectOption({ label: `E2E Course Learner — ${fixture.learnerEmail}` });
  await pathDialog.getByLabel('2. Learning Path aktif').selectOption({ label: `${fixture.overlapPathName} (${fixture.overlapPathCode})` });
  await pathDialog.getByLabel('3. Kebijakan penyelesaian').selectOption('accept_existing_completion');
  await pathDialog.getByRole('button', { name: '4. Tinjau snapshot' }).click();
  const pathReview = pathDialog.getByRole('region', { name: 'Review snapshot' });
  await expect(pathReview.getByText('Course Keamanan E2E')).toBeVisible();
  await expect(pathReview.getByText(/Akan membuat penugasan Course baru/)).toHaveCount(1);
  await pathDialog.getByRole('button', { name: 'Tugaskan dengan snapshot ini' }).click();
  await expect(page.getByRole('heading', { name: fixture.overlapPathName })).toBeVisible();

  execFileSync('php', ['tests/Support/publish-later-awareness-program-version.php', String(programId)], { env: process.env, encoding: 'utf8' });
  const activation = JSON.parse(execFileSync('php', ['tests/Support/activate-awareness-program-e2e.php', String(programId)], { env: process.env, encoding: 'utf8' }));
  expect(activation).toMatchObject({ status: 'active', created: 0, reused: 2, blocked: 1 });
  await page.goto(programUrl);
  const summary = page.getByRole('heading', { name: 'Ringkasan aktivasi' }).locator('..');
  await expect(summary).toBeVisible();
  await expect(summary.getByText('Dibuat', { exact: true }).locator('..')).toContainText('0');
  await expect(summary.getByText('Digunakan kembali', { exact: true }).locator('..')).toContainText('2');
  await expect(summary.getByText('Perlu perhatian', { exact: true }).locator('..')).toContainText('1');
  await expect(page.getByText('Penugasan yang ada menggunakan versi Course berbeda.')).toBeVisible();

  await login(page, fixture.learnerEmail);
  await page.goto('/me/courses');
  await expect(page.locator('article').filter({ hasText: 'Course Keamanan E2E' })).toHaveCount(1);
  await page.getByRole('link', { name: 'Lihat Path' }).click();
  await expect(page.getByRole('heading', { name: fixture.overlapPathName })).toBeVisible();
  const pathCourseUrl = await page.getByRole('link', { name: 'Buka Course' }).getAttribute('href');
  const pathAssignmentId = pathCourseUrl?.match(/courses\/(\d+)/)?.[1];
  expect(pathAssignmentId).toBeTruthy();
  await page.goto('/me/programs');
  await page.getByRole('link', { name: /Program Kesadaran Browser C2/ }).click();
  const programCourseUrl = await page.getByRole('link', { name: 'Lanjutkan Course' }).first().getAttribute('href');
  expect(programCourseUrl?.match(/courses\/(\d+)/)?.[1]).toBe(pathAssignmentId);

  await page.emulateMedia({ reducedMotion: 'reduce' });
  for (const theme of ['light', 'dark'] as const) {
    await page.evaluate(value => localStorage.setItem('theme', value), theme);
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      await page.screenshot({ path: test.info().outputPath(`learner-program-${theme}-${width}.png`), fullPage: true });
    }
    await assertAxe(page);
  }

  await login(page, fixture.adminEmail);
  await page.goto(programUrl);

  mkdirSync('report_artifacts/course-c2', { recursive: true });
  for (const theme of ['light', 'dark'] as const) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) await page.getByRole('button', { name: 'Ganti tema' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      await page.screenshot({ path: `report_artifacts/course-c2/program-active-${theme}-${width}.png`, fullPage: true });
    }
    await assertAxe(page);
  }
  const backLink = page.getByRole('link', { name: 'Kembali' });
  await backLink.focus();
  await expect(backLink).toBeFocused();

  expect(consoleErrors).toEqual([]);
  expect(pageErrors).toEqual([]);
  expect(serverErrors).toEqual([]);
  consoleErrors.length = 0;

  await login(page, 'course-learner@e2e.local');
  await page.goto('/tenant/awareness-programs');
  await expect(page.getByText('403')).toBeVisible();
  await login(page, 'course-empty-admin@e2e.local');
  await page.goto(`/tenant/awareness-programs/${programId}`);
  await expect(page.getByText('404')).toBeVisible();

  expect(consoleErrors).toHaveLength(2);
  expect(consoleErrors.every((message) => /status of (403|404)/.test(message))).toBe(true);
  expect(pageErrors).toEqual([]);
  expect(serverErrors).toEqual([]);
});
