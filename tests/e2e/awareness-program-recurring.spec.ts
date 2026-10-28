import { expect, test, type Locator, type Page } from '@playwright/test';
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

function runFixture(script: string, ...arguments_: string[]) {
  return JSON.parse(execFileSync('php', [script, ...arguments_], { env: process.env, encoding: 'utf8' }));
}

async function createAndScheduleProgram(page: Page, name: string, unitName: string, policy: 'fresh' | 'existing') {
  await page.goto('/tenant/awareness-programs');
  await page.getByRole('link', { name: 'Buat Program' }).first().click();
  await page.getByLabel('Nama Program').fill(name);
  await page.getByLabel(/Deskripsi/).fill(`Validasi browser ${name}.`);
  await page.getByRole('button', { name: 'Lanjut' }).click();
  await page.getByRole('button', { name: 'Organizational Unit tertentu', exact: false }).click();
  await page.getByLabel('Cari Unit organisasi').fill(unitName);
  await page.locator('.unit-choice').filter({ hasText: unitName }).click();
  await page.getByRole('button', { name: 'Lanjut' }).click();
  await page.locator('.program-choice').filter({ hasText: 'Recurring Awareness E2E' }).click();
  await page.getByRole('button', { name: 'Lanjut' }).click();
  await page.getByLabel('Mulai').fill(localDateTime(1));
  await page.getByLabel('Jatuh tempo').fill(localDateTime(14));
  await page.getByRole('button', { name: policy === 'fresh' ? 'Wajib penyelesaian baru' : 'Terima penyelesaian yang ada', exact: false }).click();
  await page.getByRole('button', { name: 'Lanjut' }).click();
  await expect(page.getByRole('heading', { name: 'Tinjau Program' })).toBeVisible();
  await page.getByRole('button', { name: 'Simpan Draft' }).click();
  await expect(page).toHaveURL(/\/tenant\/awareness-programs\/\d+$/);
  const url = page.url();
  const id = Number(url.split('/').pop());
  await page.getByRole('button', { name: 'Tinjau dan jadwalkan' }).click();
  await page.getByRole('dialog', { name: 'Jadwalkan Awareness Program?' }).getByRole('button', { name: 'Jadwalkan Program' }).click();
  await expect(page.getByRole('heading', { name: 'Konfigurasi dan cohort terkunci' })).toBeVisible();

  return { id, url };
}

async function assertAxe(page: Page) {
  const result = await new AxeBuilder({ page }).include('main').withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter((violation) => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

async function assertResponsive(page: Page, label: string, interactiveTheme = true) {
  mkdirSync('report_artifacts/course-c3', { recursive: true });
  await page.emulateMedia({ reducedMotion: 'reduce' });
  for (const theme of ['light', 'dark'] as const) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) {
      if (interactiveTheme) {
        await page.getByRole('button', { name: 'Ganti tema' }).click();
      } else {
        await page.evaluate((nextTheme) => {
          document.documentElement.setAttribute('data-theme', nextTheme);
          window.localStorage.setItem('theme', nextTheme);
        }, theme);
      }
    }
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      await page.screenshot({ path: `report_artifacts/course-c3/${label}-${theme}-${width}.png`, fullPage: true });
    }
    await assertAxe(page);
  }
}

async function assertDialogFocus(page: Page, dialog: Locator) {
  for (let index = 0; index < 5; index += 1) {
    await page.keyboard.press('Tab');
    expect(await dialog.evaluate((element) => element.contains(document.activeElement))).toBe(true);
  }
}

async function completeSingleArticle(page: Page) {
  await page.getByRole('button', { name: 'Tandai sebagai selesai' }).click();
  await expect(page.getByRole('heading', { name: /Selamat, Learner Siklus C3/ })).toBeVisible();
}

test('recurring Program cycles preserve learner evidence and safe Program UX', async ({ page }) => {
  test.setTimeout(300_000);
  const consoleErrors: string[] = [];
  const pageErrors: string[] = [];
  const serverErrors: string[] = [];
  page.on('console', (message) => { if (message.type() === 'error') consoleErrors.push(message.text()); });
  page.on('pageerror', (error) => pageErrors.push(error.message));
  page.on('response', (response) => { if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`); });

  await login(page, fixture.adminEmail);
  const first = await createAndScheduleProgram(page, 'Siklus Awareness C3 Pertama', fixture.programRecurringUnitName, 'fresh');
  expect(runFixture('tests/Support/activate-awareness-program-c3-e2e.php', String(first.id))).toMatchObject({ status: 'active', created: 1, reused: 0, blocked: 0 });

  await login(page, fixture.recurringLearnerEmail);
  await page.goto('/me/programs');
  await expect(page.getByRole('heading', { name: 'Program Saya', exact: true })).toBeVisible();
  await assertResponsive(page, 'my-programs-active', false);
  await page.getByRole('link', { name: /Siklus Awareness C3 Pertama/ }).click();
  await expect(page.getByText('0 dari 1 Course')).toBeVisible();
  const programBack = page.getByRole('link', { name: 'Kembali ke Program' });
  await programBack.focus();
  await expect(programBack).toBeFocused();
  await assertResponsive(page, 'program-detail-active', false);
  await page.getByRole('link', { name: 'Lanjutkan Course' }).first().click();
  await expect(page.getByRole('heading', { name: 'Praktik Siklus Aman', exact: true })).toBeVisible();
  await completeSingleArticle(page);
  await page.goto(`/me/programs/${first.id}`);
  await expect(page.getByText('1 dari 1 Course')).toBeVisible();
  await expect(page.getByRole('link', { name: 'Lihat sertifikat' })).toBeVisible();

  await login(page, fixture.adminEmail);
  await page.goto(first.url);
  await page.getByRole('button', { name: 'Selesaikan Program' }).click();
  const firstCompletionDialog = page.getByRole('dialog', { name: 'Selesaikan Awareness Program?' });
  await expect(firstCompletionDialog).toContainText('1 selesai penuh');
  await assertDialogFocus(page, firstCompletionDialog);
  await firstCompletionDialog.getByRole('button', { name: 'Selesaikan Program' }).click();
  await expect(page.getByText('Program selesai secara administratif')).toBeVisible();

  const second = await createAndScheduleProgram(page, 'Siklus Awareness C3 Kedua', fixture.programRecurringUnitName, 'fresh');
  expect(runFixture('tests/Support/activate-awareness-program-c3-e2e.php', String(second.id))).toMatchObject({ status: 'active', created: 1, reused: 0, blocked: 0 });
  await page.reload();
  await page.getByRole('button', { name: 'Selesaikan Program' }).click();
  const lateCompletionDialog = page.getByRole('dialog', { name: 'Selesaikan Awareness Program?' });
  await expect(lateCompletionDialog).toContainText('1 belum selesai');
  await assertResponsive(page, 'admin-completion-dialog', false);
  await lateCompletionDialog.getByRole('button', { name: 'Selesaikan Program' }).click();
  await expect(page.getByText('Program selesai secara administratif')).toBeVisible();

  await login(page, fixture.recurringLearnerEmail);
  await page.goto('/me/courses');
  await expect(page.getByRole('heading', { name: 'Pembelajaran Saya' })).toBeVisible();
  const activeLearningTab = page.getByRole('tab', { name: /Aktif/ });
  const completedLearningTab = page.getByRole('tab', { name: /Selesai/ });
  await expect(activeLearningTab).toBeVisible();
  await expect(completedLearningTab).toBeVisible();
  await expect(page.locator('article').filter({ hasText: 'Recurring Awareness E2E' })).toHaveCount(1);
  await assertResponsive(page, 'my-learning-current-history', false);
  await completedLearningTab.click();
  const oldCertificateUrl = await page.getByRole('link', { name: 'Lihat sertifikat' }).getAttribute('href');
  await activeLearningTab.click();
  await page.getByRole('link', { name: /Lanjutkan belajar|Mulai belajar/ }).click();
  await completeSingleArticle(page);
  await page.goto('/me/courses');
  await page.getByRole('tab', { name: /Selesai/ }).click();
  await expect(page.locator('article').filter({ hasText: 'Recurring Awareness E2E' })).toHaveCount(2);
  const certificateLinks = page.getByRole('link', { name: 'Lihat sertifikat' });
  await expect(certificateLinks).toHaveCount(2);
  const certificateUrls = await certificateLinks.evaluateAll((links) => links.map((link) => link.getAttribute('href')));
  expect(new Set(certificateUrls).size).toBe(2);
  expect(certificateUrls).toContain(oldCertificateUrl);
  for (const certificateUrl of certificateUrls) {
    await page.goto(certificateUrl!);
    await expect(page.getByRole('heading', { name: 'Sertifikat Penyelesaian' })).toBeVisible();
    await expect(page.getByRole('article').getByText('Learner Siklus C3', { exact: true })).toBeVisible();
  }

  await login(page, fixture.adminEmail);
  const existing = await createAndScheduleProgram(page, 'Siklus Awareness C3 Existing', fixture.programRecurringUnitName, 'existing');
  expect(runFixture('tests/Support/activate-awareness-program-c3-e2e.php', String(existing.id))).toMatchObject({ status: 'active', created: 0, reused: 1, blocked: 0 });
  await login(page, fixture.recurringLearnerEmail);
  await page.goto(`/me/programs/${existing.id}`);
  await expect(page.getByText('1 dari 1 Course')).toBeVisible();
  await expect(page.getByRole('link', { name: 'Lihat sertifikat' })).toBeVisible();

  await login(page, fixture.adminEmail);
  const blocked = await createAndScheduleProgram(page, 'Siklus Awareness C3 Konflik', fixture.programBlockedUnitName, 'fresh');
  runFixture('tests/Support/publish-later-awareness-program-version.php', String(blocked.id));
  const conflicting = runFixture('tests/Support/assign-current-program-course-e2e.php', String(blocked.id), fixture.blockedProgramLearnerEmail);
  expect(conflicting.course_version_id).not.toBe(conflicting.pinned_version_id);
  expect(runFixture('tests/Support/activate-awareness-program-c3-e2e.php', String(blocked.id))).toMatchObject({ status: 'active', created: 0, reused: 0, blocked: 1 });
  await login(page, fixture.blockedProgramLearnerEmail);
  await page.goto(`/me/programs/${blocked.id}`);
  await expect(page.getByText('Tidak tersedia saat ini')).toBeVisible();
  await expect(page.getByText(/Course ini belum dapat dimulai/)).toBeVisible();
  await expect(page.getByText('version_conflict')).toHaveCount(0);
  await expect(page.getByText(String(conflicting.assignment_id), { exact: true })).toHaveCount(0);

  expect(consoleErrors).toEqual([]);
  expect(pageErrors).toEqual([]);
  expect(serverErrors).toEqual([]);
});
