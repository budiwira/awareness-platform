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
  await page.waitForURL('**/dashboard');
}

function collectBrowserErrors(page: Page) {
  const errors: string[] = [];
  page.on('console', message => { if (message.type() === 'error') errors.push(`console: ${message.text()}`); });
  page.on('pageerror', error => errors.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) errors.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => { if (request.failure()?.errorText !== 'net::ERR_ABORTED') errors.push(`failed: ${request.url()}`); });
  return errors;
}

async function expectNoSeriousAxe(page: Page) {
  const result = await new AxeBuilder({ page }).include('main').withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

async function setTheme(page: Page, theme: 'light' | 'dark') {
  if (await page.locator('html').getAttribute('data-theme') === theme) return;
  const directToggle = page.getByRole('button', { name: 'Ganti tema' });
  if (await directToggle.count()) {
    await directToggle.click();
    return;
  }
  await page.getByRole('button', { name: 'Buka menu akun' }).click();
  await page.getByRole('menuitem', { name: theme === 'dark' ? 'Gunakan tema gelap' : 'Gunakan tema terang' }).click();
}

async function expectNoOverflow(page: Page) {
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

test('Tenant Admin reviews and assigns one targeted remediation without exposing Quiz answers', async ({ page }) => {
  test.setTimeout(180_000);
  const browserErrors = collectBrowserErrors(page);
  await login(page, fixture.adminEmail);
  await page.goto('/tenant/course-assignments/needs-attention');
  await expect(page.getByRole('heading', { name: 'Quiz yang kehabisan attempt' })).toBeVisible();
  await expect(page.getByText('Apa tindakan aman?')).toHaveCount(0);
  await expect(page.getByText(/correct_index|answers|question_order/i)).toHaveCount(0);

  const sourceRow = page.getByRole('row').filter({ hasText: 'Learner Tanpa Remediasi F3' });
  const assign = sourceRow.getByRole('button', { name: 'Tetapkan Course penguatan' });
  await assign.focus();
  await expect(assign).toBeFocused();
  await assign.press('Enter');
  const dialog = page.getByRole('dialog');
  await dialog.getByLabel('Course penguatan').selectOption({ label: 'Penguatan Remediasi G3 — v1' });
  await dialog.getByLabel('Alasan internal admin').fill('Penguatan internal E3 yang tidak boleh terlihat learner.');
  await dialog.getByRole('button', { name: 'Tinjau penugasan' }).click();
  await expect(dialog.getByText('Review server')).toBeVisible();
  await expect(dialog.getByText('Membuat penugasan baru')).toBeVisible();
  await dialog.getByRole('button', { name: 'Konfirmasi penugasan' }).dblclick();
  await expect(page).toHaveURL(/\/tenant\/targeted-remediations\/\d+$/);
  const remediationUrl = page.url();
  await expect(page.getByRole('heading', { name: 'Pembelajaran Tambahan' })).toBeVisible();
  await expect(page.getByText('Penguatan internal E3 yang tidak boleh terlihat learner.')).toBeVisible();

  await page.goto('/tenant/course-assignments/needs-attention');
  await expect(page.getByRole('row').filter({ hasText: 'Learner Tanpa Remediasi F3' }).getByRole('link', { name: 'Lihat pembelajaran tambahan' })).toBeVisible();
  await expect(page.getByRole('row').filter({ hasText: 'Learner Tanpa Remediasi F3' }).getByRole('button', { name: 'Tetapkan Course penguatan' })).toHaveCount(0);

  await login(page, fixture.remediationUnassignedLearnerEmail);
  await page.goto('/me/courses');
  await expect(page.getByRole('heading', { name: 'Additional Learning' })).toBeVisible();
  await expect(page.getByText('Penguatan internal E3 yang tidak boleh terlihat learner.')).toHaveCount(0);
  const continueLearning = page.getByRole('link', { name: /Mulai belajar|Lanjutkan belajar/ });
  await continueLearning.click();
  await expect(page.getByText('Penguatan Remediasi G3', { exact: true }).first()).toBeVisible();
  await expect(page.getByRole('heading', { level: 1, name: 'Praktik Penguatan Aman' })).toBeVisible();
  const completeRemediation = page.getByRole('button', { name: 'Tandai sebagai selesai' });
  const remediationCompletionResponse = page.waitForResponse(response =>
    response.request().method() === 'POST'
    && /\/me\/courses\/\d+\/items\/\d+\/complete$/.test(new URL(response.url()).pathname),
  );
  await completeRemediation.click();
  expect([302, 303]).toContain((await remediationCompletionResponse).status());
  await page.goto('/me/courses');
  await page.getByRole('tab', { name: /Selesai/ }).click();
  await expect(page.getByRole('heading', { name: 'Additional Learning' })).toBeVisible();
  await expect(page.getByRole('tabpanel').getByText('Selesai', { exact: true })).toBeVisible();

  await login(page, fixture.adminEmail);
  await page.goto(remediationUrl);
  await expect(page.getByText('Selesai', { exact: true })).toBeVisible();
  expect(browserErrors).toEqual([]);
});

test('learner blocked target wording remains neutral and omits internal reason', async ({ page }) => {
  const browserErrors = collectBrowserErrors(page);
  await login(page, fixture.remediationBlockedLearnerEmail);
  await page.goto('/me/courses');
  const additionalLearning = page.getByRole('region').filter({ has: page.getByRole('heading', { name: 'Additional Learning' }) });
  await expect(additionalLearning.getByRole('heading', { name: 'Additional Learning' })).toBeVisible();
  await expect(additionalLearning.getByText('Tindakan diperlukan', { exact: true })).toBeVisible();
  await expect(additionalLearning.getByText('Progres Anda tetap tersimpan. Tindakan berikutnya belum tersedia.')).toBeVisible();
  await expect(page.getByText('Catatan internal blocked yang tidak boleh terlihat learner.')).toHaveCount(0);
  await expect(page.getByText(/version_conflict|CourseAssignment|exception|failed employee|weak learner|high-risk/i)).toHaveCount(0);
  expect(browserErrors).toEqual([]);
});

test('targeted remediation surfaces are responsive themed reduced-motion safe and axe clean', async ({ page }) => {
  test.setTimeout(180_000);
  const browserErrors = collectBrowserErrors(page);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await login(page, fixture.remediationBlockedLearnerEmail);
  await page.goto('/me/courses');

  for (const theme of ['light', 'dark']) {
    await setTheme(page, theme as 'light' | 'dark');
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expectNoOverflow(page);
      await expect(page.getByRole('heading', { name: 'Additional Learning' })).toBeVisible();
    }
    await expectNoSeriousAxe(page);
  }
  expect(await page.getByRole('heading', { name: 'Additional Learning' }).evaluate(element => getComputedStyle(element).animationDuration)).toBe('0s');
  expect(browserErrors).toEqual([]);
});

test('IMP-7 recovery states are prioritized actionable private and visually verified', async ({ page }) => {
  test.setTimeout(180_000);
  const browserErrors = collectBrowserErrors(page);
  await page.emulateMedia({ reducedMotion: 'reduce' });

  await login(page, fixture.remediationLearnerEmail);
  for (const theme of ['light', 'dark'] as const) {
    await page.evaluate(value => localStorage.setItem('theme', value), theme);
    for (const width of theme === 'light' ? [390, 1440] : [1440]) {
      await page.setViewportSize({ width, height: 900 });
      await page.goto('/me/dashboard');
      await page.evaluate(() => document.fonts.ready);
      const needsAttention = page.getByRole('region', { name: 'Tinjau status pembelajaran' });
      await expect(needsAttention).toBeVisible();
      await expect(needsAttention.getByRole('heading', { name: 'Tinjau status pembelajaran' })).toBeVisible();
      await expect(needsAttention.getByText('Selesaikan Additional Learning yang ditugaskan sebelum kembali ke Course ini.')).toBeVisible();
      const recoveryLink = needsAttention.getByRole('link', { name: /Mulai Additional Learning|Lanjutkan Additional Learning/ });
      await expect(recoveryLink).toBeVisible();
      expect((await recoveryLink.boundingBox())?.width ?? 0).toBeGreaterThan(170);
      await expect(page.getByText(/Catatan internal|alasan pemulihan|granted_by|source_course_assignment_id/i)).toHaveCount(0);
      await expectNoOverflow(page);
      await expectNoSeriousAxe(page);
      await page.screenshot({ path: test.info().outputPath(`imp7-needs-attention-${theme}-${width}.png`), fullPage: true });
    }
  }

  await page.goto(`/me/courses/${fixture.remediationSourceAssignmentId}`);
  await expect(page.getByTestId('course-recovery-panel')).toContainText('Selesaikan Additional Learning');
  await expect(page.getByRole('link', { name: /Lanjutkan belajar|Mulai Course/ })).toHaveCount(0);
  await page.goto(`/me/courses/${fixture.remediationSourceAssignmentId}/items/${fixture.remediationSourceItemId}`);
  await expect(page.getByTestId('quiz-recovery-exhausted')).toContainText('Progres Anda telah tersimpan');
  await expect(page.getByRole('button', { name: /Coba lagi|Mulai Quiz|Lanjutkan assessment/ })).toHaveCount(0);

  await page.evaluate(() => localStorage.setItem('theme', 'light'));
  for (const width of [390, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/me/courses');
    await expect(page.getByTestId('additional-learning-section')).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Additional Learning' })).toBeVisible();
    await expect(page.getByRole('progressbar', { name: /Progres Recurring Awareness E2E/ })).toBeVisible();
    await expectNoOverflow(page);
    await page.screenshot({ path: test.info().outputPath(`imp7-additional-learning-light-${width}.png`), fullPage: true });
  }

  await login(page, fixture.restoredAttemptLearnerEmail);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/me/courses/${fixture.restoredAttemptAssignmentId}`);
  await expect(page.getByTestId('course-recovery-panel')).toContainText('Assessment tersedia kembali');
  await expect(page.getByRole('link', { name: 'Lanjutkan assessment' })).toBeVisible();
  await page.screenshot({ path: test.info().outputPath('imp7-attempt-restored-light-1440.png'), fullPage: true });
  await page.getByRole('link', { name: 'Lanjutkan assessment' }).first().click();
  await expect(page.getByTestId('quiz-attempt-restored')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Lanjutkan assessment' })).toBeVisible();
  await expect(page.getByText(/Alasan pemulihan|granted_by|audit/i)).toHaveCount(0);

  await login(page, fixture.remediationCompletedLearnerEmail);
  await page.goto('/me/courses');
  await page.getByRole('tab', { name: /Selesai/ }).click();
  await expect(page.getByTestId('additional-learning-section')).toContainText('Pembelajaran tambahan telah selesai');
  await page.screenshot({ path: test.info().outputPath('imp7-additional-learning-completed-light-1440.png'), fullPage: true });
  await expectNoSeriousAxe(page);
  expect(browserErrors).toEqual([]);
});
